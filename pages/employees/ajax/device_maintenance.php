<?php
header('Content-Type: application/json');

try {
    require_once __DIR__ . '/../../../config/config.php';

    if (!canEdit('employees')) {
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية']);
        exit;
    }

    $deviceId = $_POST['device_id'] ?? $_GET['device_id'] ?? null;
    $action   = $_POST['action'] ?? $_GET['action'] ?? '';

    if (!$deviceId || !$action) {
        echo json_encode(['success' => false, 'message' => 'بيانات ناقصة']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ? AND status = 'active'");
    $stmt->execute([$deviceId]);
    $device = $stmt->fetch();

    if (!$device) {
        echo json_encode(['success' => false, 'message' => 'الجهاز غير موجود أو غير نشط']);
        exit;
    }

    date_default_timezone_set('Asia/Damascus');
    require_once __DIR__ . '/../zk/zk_device.php';

    $zk = new ZKDevice($device['device_ip'], $device['device_port'] ?: 4370);

    if (!$zk->connect()) {
        echo json_encode(['success' => false, 'message' => 'فشل الاتصال بالجهاز']);
        exit;
    }

    switch ($action) {

        case 'backup':
            $data = $zk->backupData();
            $zk->disconnect();

            $backup = [
                'device_name' => $device['device_name'],
                'device_ip'   => $device['device_ip'],
                'timestamp'   => date('Y-m-d H:i:s'),
                'data'        => $data,
            ];

            $filename = 'backup_' . $device['device_name'] . '_' . date('Ymd_His') . '.json';
            $filepath = dirname(__DIR__, 4) . '/becenter_private_backups/' . $filename;

            if (!is_dir(dirname($filepath))) {
                mkdir(dirname($filepath), 0755, true);
            }

            file_put_contents($filepath, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            echo json_encode([
                'success'  => true,
                'message'  => 'تم عمل نسخة احتياطية بنجاح',
                'filename' => $filename,
                'filepath' => 'backups/' . $filename,
                'users'    => count($data['users'] ?? []),
                'attendance_count' => count($data['attendance'] ?? []),
            ]);
            exit;

        case 'download_backup':
            $backupData = $zk->backupData();
            $zk->disconnect();

            $backup = [
                'device_name' => $device['device_name'],
                'device_ip'   => $device['device_ip'],
                'timestamp'   => date('Y-m-d H:i:s'),
                'data'        => $backupData,
            ];

            $json = json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            header('Content-Type: application/json');
            header('Content-Disposition: attachment; filename="backup_' . $device['device_name'] . '_' . date('Ymd_His') . '.json"');
            echo $json;
            exit;

        case 'restore':
            $restoreType = $_POST['restore_type'] ?? 'users';

            if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
                $zk->disconnect();
                echo json_encode(['success' => false, 'message' => 'الرجاء اختيار ملف النسخة الاحتياطية']);
                exit;
            }

            $content = file_get_contents($_FILES['backup_file']['tmp_name']);
            $backup = json_decode($content, true);

            if (!$backup || !isset($backup['data'])) {
                $zk->disconnect();
                echo json_encode(['success' => false, 'message' => 'ملف النسخة الاحتياطية غير صالح']);
                exit;
            }

            $data = $backup['data'];
            $msg = '';

            if ($restoreType === 'users' || $restoreType === 'all') {
                if (!empty($data['users'])) {
                    $count = $zk->restoreUsers($data['users']);
                    $msg .= "تمت استعادة $count مستخدم. ";
                }
            }

            if ($restoreType === 'all') {
                if (!empty($data['attendance'])) {
                    $count = $zk->restoreAttendance($data['attendance']);
                    $msg .= "تمت استعادة $count سجل حضور. ";
                }
            }

            $zk->disconnect();
            echo json_encode([
                'success' => true,
                'message' => $msg ?: 'تمت الاستعادة بنجاح',
            ]);
            exit;

        case 'clear':
            $clearType = $_POST['clear_type'] ?? 'attendance';
            $msg = '';

            if ($clearType === 'attendance') {
                if ($zk->clearAttendance()) {
                    $msg = 'تم مسح سجلات الحضور من الجهاز بنجاح';
                } else {
                    $zk->disconnect();
                    echo json_encode(['success' => false, 'message' => 'فشل مسح سجلات الحضور']);
                    exit;
                }
            } elseif ($clearType === 'users') {
                $users = $zk->getUsers();
                $count = 0;
                foreach ($users as $u) {
                    $uid = (int)($u['uid'] ?? 0);
                    if ($uid && $zk->deleteUser($uid)) {
                        $count++;
                    }
                }
                $msg = "تم حذف $count مستخدم من الجهاز";
            } elseif ($clearType === 'all') {
                if ($zk->clearAllData()) {
                    $msg = 'تم مسح جميع البيانات (المستخدمين وسجلات الحضور) من الجهاز';
                } else {
                    $zk->disconnect();
                    echo json_encode(['success' => false, 'message' => 'فشل مسح جميع البيانات']);
                    exit;
                }
            } elseif ($clearType === 'factory_reset') {
                if ($zk->factoryReset()) {
                    $msg = 'تم إعادة ضبط المصنع — سيتم إعادة تشغيل الجهاز';
                } else {
                    $zk->disconnect();
                    echo json_encode(['success' => false, 'message' => 'فشل إعادة ضبط المصنع']);
                    exit;
                }
            } else {
                $zk->disconnect();
                echo json_encode(['success' => false, 'message' => 'نوع الحذف غير معروف']);
                exit;
            }

            $zk->disconnect();
            echo json_encode(['success' => true, 'message' => $msg]);
            exit;

        default:
            $zk->disconnect();
            echo json_encode(['success' => false, 'message' => 'إجراء غير معروف']);
            exit;
    }

} catch (Throwable $e) {
    error_log("device_maintenance error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'خطأ: ' . $e->getMessage()]);
}
