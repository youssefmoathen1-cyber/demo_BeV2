<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../../config/config.php';

date_default_timezone_set('Asia/Damascus');

try {
    $pdo->beginTransaction();

    // Get all temp records
    $stmt = $pdo->query("SELECT * FROM temp_attendance ORDER BY device_user_id, attendance_datetime");
    $tempRecords = $stmt->fetchAll();

    if (empty($tempRecords)) {
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'لا توجد سجلات مؤقتة للترحيل', 'count' => 0]);
        exit;
    }

    // Group by device_user_id + date
    $grouped = [];
    foreach ($tempRecords as $rec) {
        $date = date('Y-m-d', strtotime($rec['attendance_datetime']));
        $key = $rec['device_user_id'] . '_' . $date;
        $grouped[$key][] = $rec;
    }

    // Get employee map (device_user_id → employee_id)
    $empStmt = $pdo->query("SELECT id, device_user_id FROM employees WHERE device_user_id IS NOT NULL AND device_user_id != '' AND deleted_at IS NULL");
    $empMap = [];
    foreach ($empStmt as $r) {
        $empMap[trim($r['device_user_id'])] = $r['id'];
    }

    $transferred = 0;
    $skipped = 0;

    foreach ($grouped as $key => $records) {
        usort($records, fn($a, $b) => strtotime($a['attendance_datetime']) - strtotime($b['attendance_datetime']));

        $deviceUserId = $records[0]['device_user_id'];
        $workDate = date('Y-m-d', strtotime($records[0]['attendance_datetime']));

        if (!isset($empMap[$deviceUserId])) {
            $skipped += count($records);
            continue;
        }

        $employeeId = $empMap[$deviceUserId];

        // Check if attendance record ALREADY EXISTS for this employee + date
        $checkStmt = $pdo->prepare("SELECT id FROM attendance WHERE employee_id = ? AND work_date = ?");
        $checkStmt->execute([$employeeId, $workDate]);
        if ($checkStmt->fetch()) {
            $skipped += count($records);
            continue;
        }

        // Check if attachments work-hours record exists
        $checkWhStmt = $pdo->prepare("SELECT id FROM attachments WHERE source_type = 'WORK_HOURS' AND employee_id = ? AND work_date = ?");
        $checkWhStmt->execute([$employeeId, $workDate]);
        $whExists = $checkWhStmt->fetch();

        // Determine check_in (first) and check_out (last)
        $checkIn = null;
        $checkOut = null;

        foreach ($records as $record) {
            $recordHour = (int)date('G', strtotime($record['attendance_datetime']));

            // Midnight cross-over handling (00:00-05:00)
            if ($recordHour >= 0 && $recordHour <= 5) {
                $prevDay = date('Y-m-d', strtotime($workDate . ' -1 day'));
                $prevCheck = $pdo->prepare("SELECT id, check_out FROM attendance WHERE employee_id = ? AND work_date = ?");
                $prevCheck->execute([$employeeId, $prevDay]);
                $prevRecord = $prevCheck->fetch();

                if ($prevRecord && $prevRecord['check_out'] === null) {
                    $updatePrev = $pdo->prepare("UPDATE attendance SET check_out = ?, updated_at = NOW() WHERE id = ?");
                    $updatePrev->execute([$record['attendance_datetime'], $prevRecord['id']]);
                    continue;
                }
            }

            if ($checkIn === null) {
                $checkIn = $record['attendance_datetime'];
            }
            $checkOut = $record['attendance_datetime'];
        }

        if ($checkIn === null) {
            $skipped += count($records);
            continue;
        }

        // Calculate total hours
        $totalHours = 0;
        if ($checkOut) {
            $totalSeconds = strtotime($checkOut) - strtotime($checkIn);
            $totalHours = round(max(0, $totalSeconds) / 3600, 2);
        }
        $overtime = max(0, $totalHours - 8);

        // Insert into attendance (NEW record only)
        $insertAttStmt = $pdo->prepare("
            INSERT INTO attendance (employee_id, work_date, check_in, check_out, status, created_at)
            VALUES (?, ?, ?, ?, 'present', NOW())
        ");
        $insertAttStmt->execute([$employeeId, $workDate, $checkIn, $checkOut]);

        // Insert into attachments (only if not exists)
        if (!$whExists) {
            $insertWhStmt = $pdo->prepare("
                INSERT INTO attachments (attachment_uuid, source_type, source_id, employee_id, work_date, check_in, check_out, total_hours, overtime_hours, status, file_name, file_path, created_at)
                VALUES (UUID(), 'WORK_HOURS', ?, ?, ?, ?, ?, ?, ?, 'PRESENT', '', '', NOW())
            ");
            $insertWhStmt->execute([$employeeId, $employeeId, $workDate, $checkIn, $checkOut, $totalHours, $overtime]);
        }

        $transferred++;
    }

    // Clear temp table
    $pdo->exec("DELETE FROM temp_attendance");
    $pdo->commit();

    $msg = "تم ترحيل {$transferred} يوم عمل بنجاح";
    if ($skipped > 0) $msg .= "، تجاوز {$skipped} سجل (موجودة مسبقاً أو بدون موظف)";

    echo json_encode([
        'success' => true,
        'message' => $msg,
        'count' => $transferred,
        'skipped' => $skipped,
    ]);

} catch (Exception $e) {
    $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => 'خطأ في الترحيل: ' . $e->getMessage()]);
}
