<?php
/**
 * shift_helper.php - دوال مساعدة لنظام الورديات
 * تُستخدم في sync_attendance.php و PayrollCalculator.php
 */

/**
 * تحديد وردية موظف في تاريخ معين
 * @param PDO $pdo
 * @param int $employeeId
 * @param string $date Y-m-d
 * @return array|null shift row or null
 */
function getEmployeeShift(PDO $pdo, int $employeeId, string $date): ?array {
    // 1. Check overrides first (per-day exceptions)
    $stmt = $pdo->prepare("
        SELECT s.* FROM employee_shift_overrides o
        JOIN shifts s ON o.shift_id = s.id
        WHERE o.employee_id = ? AND o.date = ? AND s.is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$employeeId, $date]);
    $shift = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($shift) return $shift;

    // 2. Check weekly pattern
    $dayOfWeek = (int)date('w', strtotime($date)); // 0=Sunday, 1=Monday...
    $stmt = $pdo->prepare("
        SELECT s.* FROM employee_shift_patterns p
        JOIN shifts s ON p.shift_id = s.id
        WHERE p.employee_id = ? AND p.day_of_week = ?
        AND (p.effective_to IS NULL OR p.effective_to >= ?)
        AND p.effective_from <= ? AND s.is_active = 1
        ORDER BY p.effective_from DESC
        LIMIT 1
    ");
    $stmt->execute([$employeeId, $dayOfWeek, $date, $date]);
    $shift = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($shift) return $shift;

    // 3. Check default shift_id on employees table
    $stmt = $pdo->prepare("
        SELECT s.* FROM employees e
        JOIN shifts s ON e.shift_id = s.id
        WHERE e.id = ? AND s.is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$employeeId]);
    $shift = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($shift) return $shift;

    // 4. Check employee_attendance_settings.default_shift_id
    $stmt = $pdo->prepare("
        SELECT s.* FROM employee_attendance_settings eas
        JOIN shifts s ON eas.default_shift_id = s.id
        WHERE eas.employee_id = ? AND s.is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$employeeId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * حساب ساعات العمل الفعلية بناءً على الوردية
 * @param string $checkIn datetime
 * @param string $checkOut datetime
 * @param array $shift shift row
 * @return array{total_hours: float, overtime_hours: float, expected_hours: float, is_late: bool, is_early: bool}
 */
function calculateShiftHours(string $checkIn, string $checkOut, array $shift): array {
    $shiftStart = $shift['start_time']; // '10:00:00'
    $shiftEnd = $shift['end_time'];     // '20:00:00'
    $overnight = (bool)($shift['overnight'] ?? 0);

    $checkInTs = strtotime($checkIn);
    $checkOutTs = strtotime($checkOut);

    // Build shift start/end timestamps for this date
    $datePart = substr($checkIn, 0, 10);
    $shiftStartTs = strtotime($datePart . ' ' . $shiftStart);
    $shiftEndTs = strtotime($datePart . ' ' . $shiftEnd);

    // For overnight shifts, shift end is on the next day
    if ($overnight && $shiftEnd <= $shiftStart) {
        $shiftEndTs = strtotime($datePart . ' ' . $shiftEnd . ' +1 day');
    }

    // If check_out is on next day (overnight or night shift)
    if ($checkOutTs < $checkInTs) {
        $checkOutTs = strtotime($checkOut . ' +1 day');
    }

    $totalHours = round(($checkOutTs - $checkInTs) / 3600, 2);
    $expectedHours = round(($shiftEndTs - $shiftStartTs) / 3600, 2);

    // Late check-in (15 min grace period)
    $graceMinutes = 15;
    $lateThreshold = $shiftStartTs + ($graceMinutes * 60);
    $isLate = $checkInTs > $lateThreshold;

    // Early leave
    $earlyGrace = 15 * 60; // 15 min grace
    $isEarly = $checkOutTs < ($shiftEndTs - $earlyGrace);

    // Overtime: hours worked beyond expected shift duration
    $overtime = max(0, $totalHours - $expectedHours);

    return [
        'total_hours' => $totalHours,
        'overtime_hours' => round($overtime, 2),
        'expected_hours' => $expectedHours,
        'is_late' => $isLate,
        'is_early' => $isEarly,
    ];
}
