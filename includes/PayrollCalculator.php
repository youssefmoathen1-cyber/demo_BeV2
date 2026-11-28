<?php

class PayrollCalculator {
    private $pdo;
    private $employee_id;
    private $salary_month;
    private $year;
    private $month;

    private $base_salary = 0;
    private $hourly_rate = 0;
    private $total_hours = 0;
    private $hourly_amount = 0;
    private $commission_amount = 0;
    private $overtime_hours = 0;
    private $overtime_amount = 0;
    private $allowances_total = 0;
    private $bonus_amount = 0;

    private $absence_deduction = 0;
    private $late_penalty = 0;
    private $loan_installment = 0;
    private $tax_deduction = 0;
    private $insurance_deduction = 0;
    private $permission_deduction = 0;
    private $other_deductions = 0;
    private $total_deductions = 0;

    private $gross_salary = 0;
    private $net_salary = 0;

    private $settings = [];
    private $attendanceSettings = [];
    private $commissionDetails = [];
    private $savedSalaryId = null;

    public function __construct($pdo, $employee_id, $salary_month) {
        $this->pdo = $pdo;
        $this->employee_id = $employee_id;
        $this->salary_month = $salary_month;

        $date = DateTime::createFromFormat('Y-m-d', $this->salary_month);
        if (!$date) {
            throw new Exception('تاريخ الراتب يجب أن يكون بصيغة Y-m-01');
        }

        $this->year = (int)$date->format('Y');
        $this->month = (int)$date->format('m');

        $this->loadSettings();
        $this->loadAttendanceSettings();
    }

    private function loadSettings() {
        try {
            $stmt = $this->pdo->prepare("SELECT setting_key, setting_value FROM salary_settings");
            $stmt->execute();
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($results as $row) {
                $this->settings[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Exception $e) {
            error_log("خطأ في تحميل إعدادات الرواتب: " . $e->getMessage());
        }
    }

    private function loadAttendanceSettings() {
        try {
            $stmt = $this->pdo->prepare("
                SELECT 
                    e.monthly_hours_cap,
                    e.overtime_rate as emp_overtime_rate,
                    e.overtime_rate_hourly as emp_overtime_hourly_rate,
                    eas.monthly_working_hours,
                    eas.overtime_rate as att_overtime_rate,
                    eas.overtime_hourly_rate,
                    eas.late_penalty_per_hour,
                    eas.monthly_permission_hours,
                    eas.enable_attendance_tracking,
                    eas.late_grace_minutes,
                    eas.early_leave_grace_minutes
                FROM employees e
                LEFT JOIN employee_attendance_settings eas 
                    ON e.id = eas.employee_id AND eas.is_active = 1
                WHERE e.id = ?
            ");
            $stmt->execute([$this->employee_id]);
            $this->attendanceSettings = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log("خطأ في تحميل إعدادات الحضور: " . $e->getMessage());
            $this->attendanceSettings = [];
        }
    }

    private function getSetting($key, $default = 0) {
        return isset($this->settings[$key]) ? (float)$this->settings[$key] : $default;
    }

    private function getMonthlyWorkingHours() {
        if (!empty($this->attendanceSettings['enable_attendance_tracking'])) {
            if (!empty($this->attendanceSettings['monthly_working_hours'])) {
                return (float)$this->attendanceSettings['monthly_working_hours'];
            }
        }
        if (!empty($this->attendanceSettings['monthly_hours_cap'])) {
            return (float)$this->attendanceSettings['monthly_hours_cap'];
        }
        return $this->getSetting('monthly_working_hours', 160);
    }

    private function getOvertimeHourlyRate() {
        if (!empty($this->attendanceSettings['enable_attendance_tracking'])) {
            if (!empty($this->attendanceSettings['overtime_hourly_rate'])) {
                return (float)$this->attendanceSettings['overtime_hourly_rate'];
            }
            if (!empty($this->attendanceSettings['att_overtime_rate'])) {
                return $this->hourly_rate * (float)$this->attendanceSettings['att_overtime_rate'];
            }
        }
        if (!empty($this->attendanceSettings['emp_overtime_hourly_rate'])) {
            return (float)$this->attendanceSettings['emp_overtime_hourly_rate'];
        }
        $multiplier = $this->getSetting('overtime_multiplier', 1.5);
        return $this->hourly_rate * $multiplier;
    }

    private function getLatePenaltyPerHour() {
        if (!empty($this->attendanceSettings['enable_attendance_tracking'])) {
            return (float)$this->attendanceSettings['late_penalty_per_hour'];
        }
        return $this->getSetting('late_penalty', 0);
    }

    private function getMonthlyPermissionHours() {
        if (!empty($this->attendanceSettings['enable_attendance_tracking'])) {
            return (float)$this->attendanceSettings['monthly_permission_hours'];
        }
        return 0;
    }

    public function calculate() {
        try {
            $this->loadEmployeeData();
            $this->calculateCommissions();
            $this->calculateOvertime();
            $this->calculateAllowances();
            $this->calculateDeductions();
            $this->calculatePermissionDeduction();
            $this->calculateNetSalary();

            return $this->getSalaryData();
        } catch (Exception $e) {
            error_log("خطأ في حساب الراتب: " . $e->getMessage());
            throw $e;
        }
    }

    private function loadEmployeeData() {
        $stmt = $this->pdo->prepare("
            SELECT 
                e.id,
                e.first_name,
                e.last_name,
                e.employee_type,
                e.employment_status,
                es.base_salary,
                es.hourly_rate,
                es.commission_rate,
                es.commission_type,
                es.performance_bonus,
                es.target_revenue
            FROM employees e
            LEFT JOIN employee_salaries es ON e.id = es.employee_id AND es.is_active = 1
            WHERE e.id = ?
        ");
        $stmt->execute([$this->employee_id]);
        $data = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$data) {
            throw new Exception("الموظف غير موجود أو لا توجد بيانات راتب");
        }

        $this->base_salary = (float)($data['base_salary'] ?? 0);
        $this->hourly_rate = (float)($data['hourly_rate'] ?? 0);
        $this->bonus_amount = (float)($data['performance_bonus'] ?? 0);
    }

    private function calculateCommissions() {
        $this->commissionDetails = [];
        try {
            $stmt = $this->pdo->prepare("
                SELECT e.employee_type
                FROM employees e
                WHERE e.id = ?
            ");
            $stmt->execute([$this->employee_id]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$data) {
                $this->commission_amount = 0;
                return;
            }

            $employee_type = $data['employee_type'];
            $first_day = $this->salary_month;
            $last_day = date('Y-m-t', strtotime($first_day));

            if ($employee_type === 'DOCTOR') {
                $this->calculateDoctorCommissionByDepartment($first_day, $last_day);
            } elseif (in_array($employee_type, ['NURSE', 'LAB_TECH'])) {
                $this->calculateAssistantCommissionByDepartment($first_day, $last_day);
            } elseif ($employee_type === 'TECHNICIAN') {
                // محاولة مسار الطبيب أولاً (لدى بعض الفنيين سجلات كطبيب)
                $prevCommission = $this->commission_amount;
                $this->calculateDoctorCommissionByDepartment($first_day, $last_day);
                if ($this->commission_amount <= 0) {
                    $this->commission_amount = $prevCommission;
                    $this->calculateAssistantCommissionByDepartment($first_day, $last_day);
                }
            }
        } catch (Exception $e) {
            error_log("خطأ في حساب العمولات: " . $e->getMessage());
            $this->commission_amount = 0;
        }
    }

    /**
     * حساب العمولة حسب كل قسم على حدة
     */
    private function calculateDoctorCommissionByDepartment($first_day, $last_day) {
        $stmt = $this->pdo->prepare("
            SELECT 
                s.department_id,
                COALESCE(SUM(r.amount_in_usd * (ii.total_price / NULLIF(i.total_amount, 0))), 0) as dept_collected,
                COALESCE(ed.commission_rate, 0) as commission_rate,
                GROUP_CONCAT(DISTINCT CONCAT(r.id, ':', r.amount_in_usd, ':', COALESCE(pat.first_name, ''), ' ', COALESCE(pat.last_name, ''), ':', COALESCE(r.payment_date, '')) SEPARATOR '|') as receipts_data
            FROM receivables r
            INNER JOIN invoices i ON r.invoice_id = i.id
            INNER JOIN invoice_items ii ON ii.invoice_id = i.id
            INNER JOIN services s ON ii.service_id = s.id
            INNER JOIN patient_visits pv ON i.visit_id = pv.id
            LEFT JOIN patients pat ON pv.patient_id = pat.id
            LEFT JOIN employee_departments ed ON ed.employee_id = ? AND ed.department_id = s.department_id AND ed.is_active = 1
            WHERE pv.doctor_id = ?
            AND r.payment_date BETWEEN ? AND ?
            AND r.status = 'COMPLETED'
            AND r.transaction_type = 'PAYMENT'
            AND r.deleted_at IS NULL
            AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
            GROUP BY s.department_id, ed.commission_rate
        ");
        $stmt->execute([$this->employee_id, $this->employee_id, $first_day, $last_day]);
        $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $total_commission = 0;
        $entries = [];
        foreach ($departments as $dept) {
            $collected = (float)$dept['dept_collected'];
            $rate = (float)$dept['commission_rate'];
            if ($rate > 0) {
                $comm = $collected * ($rate / 100);
                $total_commission += $comm;
                $entries[] = [
                    'department_id' => (int)$dept['department_id'],
                    'base_amount' => $collected,
                    'commission_rate' => $rate,
                    'commission_amount' => $comm,
                    'receipts_data' => $dept['receipts_data'] ?? ''
                ];
            }
        }

        $this->commission_amount = $total_commission;
        $this->commissionDetails[] = [
            'source' => 'doctor',
            'entries' => $entries,
            'total_commission' => $total_commission
        ];

        error_log("PayrollCalculator: Doctor {$this->employee_id} commission = {$total_commission} from " . count($departments) . " departments");
    }

    /**
     * حساب عمولة المساعدين (ممرضين، فنيي مختبر) حسب القسم
     */
    private function calculateAssistantCommissionByDepartment($first_day, $last_day) {
        $stmt = $this->pdo->prepare("
            SELECT 
                s.department_id,
                COALESCE(SUM(vp.final_price), 0) as dept_value,
                COUNT(*) as dept_count,
                COALESCE(ed.commission_rate, 0) as commission_rate,
                COALESCE(ed.commission_type, 'COLLECTED') as commission_type,
                GROUP_CONCAT(DISTINCT CONCAT(vp.id, ':', vp.final_price, ':', COALESCE(pat.first_name, ''), ' ', COALESCE(pat.last_name, '')) SEPARATOR '|') as procedures_data
            FROM visit_procedures vp
            JOIN services s ON vp.service_id = s.id
            LEFT JOIN patient_visits pv ON vp.visit_id = pv.id
            LEFT JOIN patients pat ON pv.patient_id = pat.id
            LEFT JOIN employee_departments ed ON ed.employee_id = ? AND ed.department_id = s.department_id AND ed.is_active = 1
            WHERE vp.assistant_id = ?
            AND DATE(vp.created_at) BETWEEN ? AND ?
            AND vp.status = 'COMPLETED'
            GROUP BY s.department_id, ed.commission_rate, ed.commission_type
        ");
        $stmt->execute([$this->employee_id, $this->employee_id, $first_day, $last_day]);
        $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $total_commission = 0;
        $entries = [];
        foreach ($departments as $dept) {
            $rate = (float)$dept['commission_rate'];
            if ($rate <= 0) continue;

            $type = $dept['commission_type'];
            if ($type === 'PROCEDURE') {
                $comm = (int)$dept['dept_count'] * $rate;
            } else {
                $comm = (float)$dept['dept_value'] * ($rate / 100);
            }
            $total_commission += $comm;
            $entries[] = [
                'department_id' => (int)$dept['department_id'],
                'dept_value' => (float)$dept['dept_value'],
                'dept_count' => (int)$dept['dept_count'],
                'commission_rate' => $rate,
                'commission_type' => $type,
                'commission_amount' => $comm,
                'procedures_data' => $dept['procedures_data'] ?? ''
            ];
        }
        $this->commission_amount = $total_commission;
        $this->commissionDetails[] = [
            'source' => 'assistant',
            'entries' => $entries,
            'total_commission' => $total_commission
        ];
    }

    private function calculateOvertime() {
        try {
            $monthly_hours = $this->getMonthlyWorkingHours();
            $overtime_hourly_rate = $this->getOvertimeHourlyRate();

            $first_day = $this->salary_month;
            $last_day = date('Y-m-t', strtotime($first_day));

            $stmt = $this->pdo->prepare("
                SELECT COALESCE(SUM(total_hours), 0) as total_hours
                FROM attachments
                WHERE employee_id = ? AND work_date BETWEEN ? AND ? AND source_type = 'WORK_HOURS'
            ");
            $stmt->execute([$this->employee_id, $first_day, $last_day]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->total_hours = (float)($result['total_hours'] ?? 0);

            if ($this->total_hours > $monthly_hours) {
                $this->overtime_hours = $this->total_hours - $monthly_hours;
                $this->overtime_amount = $this->overtime_hours * $overtime_hourly_rate;
            } else {
                $this->overtime_hours = 0;
                $this->overtime_amount = 0;
            }

            $this->hourly_amount = min($this->total_hours, $monthly_hours) * $this->hourly_rate;
        } catch (Exception $e) {
            error_log("خطأ في حساب الساعات الإضافية: " . $e->getMessage());
            $this->total_hours = 0;
            $this->overtime_hours = 0;
            $this->overtime_amount = 0;
            $this->hourly_amount = 0;
        }
    }

    private function calculateAllowances() {
        try {
            $first_day = $this->salary_month;
            $last_day = date('Y-m-t', strtotime($first_day));

            $stmt = $this->pdo->prepare("
                SELECT COALESCE(SUM(amount), 0) as total
                FROM salary_allowances
                WHERE employee_id = ?
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
                AND is_active = 1
            ");
            $stmt->execute([$this->employee_id, $last_day, $first_day]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->allowances_total = (float)($result['total'] ?? 0);
        } catch (Exception $e) {
            error_log("خطأ في حساب العلاوات: " . $e->getMessage());
            $this->allowances_total = 0;
        }
    }

    private function calculateDeductions() {
        try {
            $first_day = $this->salary_month;
            $last_day = date('Y-m-t', strtotime($first_day));

            $this->calculateAbsenceDeductions($first_day, $last_day);
            $this->calculateLoanDeductions();

            $this->tax_deduction = $this->getSetting('tax_percentage', 0) * ($this->gross_salary / 100);
            $this->insurance_deduction = $this->getSetting('insurance_percentage', 0) * ($this->gross_salary / 100);

            $this->getOtherDeductions($first_day, $last_day);
        } catch (Exception $e) {
            error_log("خطأ في حساب الاستقطاعات: " . $e->getMessage());
            $this->total_deductions = 0;
        }
    }

    private function calculateAbsenceDeductions($first_day, $last_day) {
        try {
            $stmt = $this->pdo->prepare("
                SELECT 
                    COALESCE(SUM(CASE WHEN status = 'ABSENT' THEN 1 ELSE 0 END), 0) as absent_days,
                    COALESCE(SUM(CASE WHEN status = 'LATE' THEN 1 ELSE 0 END), 0) as late_count
                FROM attachments
                WHERE employee_id = ? AND work_date BETWEEN ? AND ? AND source_type = 'WORK_HOURS'
            ");
            $stmt->execute([$this->employee_id, $first_day, $last_day]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            $absent_days = (int)($result['absent_days'] ?? 0);
            $late_count = (int)($result['late_count'] ?? 0);

            $daily_salary = $this->base_salary / 30;
            $this->absence_deduction = $absent_days * $daily_salary;

            $late_penalty_per_hour = $this->getLatePenaltyPerHour();
            $this->late_penalty = $late_count * $late_penalty_per_hour;
        } catch (Exception $e) {
            error_log("خطأ في حساب استقطاعات الغيابات: " . $e->getMessage());
            $this->absence_deduction = 0;
            $this->late_penalty = 0;
        }
    }

    private function calculatePermissionDeduction() {
        try {
            $monthly_permission_hours = $this->getMonthlyPermissionHours();
            if ($monthly_permission_hours <= 0) {
                $this->permission_deduction = 0;
                return;
            }

            $first_day = $this->salary_month;
            $last_day = date('Y-m-t', strtotime($first_day));

            $stmt = $this->pdo->prepare("
                SELECT COALESCE(SUM(total_hours), 0) as total_permission_hours
                FROM employee_permissions
                WHERE employee_id = ?
                AND permission_date BETWEEN ? AND ?
                AND status = 'APPROVED'
            ");
            $stmt->execute([$this->employee_id, $first_day, $last_day]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $total_permission_hours = (float)($result['total_permission_hours'] ?? 0);

            if ($total_permission_hours > $monthly_permission_hours) {
                $excess_hours = $total_permission_hours - $monthly_permission_hours;
                $this->permission_deduction = $excess_hours * $this->hourly_rate;
            }
        } catch (Exception $e) {
            error_log("خطأ في حساب استقطاع الإذونات: " . $e->getMessage());
            $this->permission_deduction = 0;
        }
    }

    private function calculateLoanDeductions() {
        try {
            $stmt = $this->pdo->prepare("
                SELECT COALESCE(SUM(ei.amount), 0) as total_installments
                FROM employee_loan_installments ei
                INNER JOIN employee_loans el ON ei.loan_id = el.id
                WHERE el.employee_id = ?
                AND ei.payment_month = ?
                AND ei.status = 'PENDING'
            ");
            $stmt->execute([$this->employee_id, $this->salary_month]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->loan_installment = (float)($result['total_installments'] ?? 0);
        } catch (Exception $e) {
            error_log("خطأ في حساب استقطاعات القروض: " . $e->getMessage());
            $this->loan_installment = 0;
        }
    }

    private function getOtherDeductions($first_day, $last_day) {
        try {
            $stmt = $this->pdo->prepare("
                SELECT COALESCE(SUM(amount), 0) as total
                FROM salary_deductions
                WHERE employee_id = ?
                AND effective_from <= ?
                AND (effective_to IS NULL OR effective_to >= ?)
                AND deduction_type NOT IN ('ABSENCE', 'LATE', 'LOAN', 'TAX', 'INSURANCE')
            ");
            $stmt->execute([$this->employee_id, $last_day, $first_day]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->other_deductions = (float)($result['total'] ?? 0);
        } catch (Exception $e) {
            error_log("خطأ في الحصول على استقطاعات أخرى: " . $e->getMessage());
            $this->other_deductions = 0;
        }
    }

    private function calculateNetSalary() {
        $this->gross_salary = $this->base_salary 
                            + $this->hourly_amount 
                            + $this->commission_amount 
                            + $this->allowances_total 
                            + $this->overtime_amount
                            + $this->bonus_amount;

        $this->total_deductions = $this->absence_deduction + $this->late_penalty 
                                + $this->loan_installment + $this->tax_deduction 
                                + $this->insurance_deduction + $this->permission_deduction
                                + $this->other_deductions;

        $this->net_salary = $this->gross_salary - $this->total_deductions;

        if ($this->net_salary < 0) {
            $this->net_salary = 0;
        }
    }

    public function getSalaryData() {
        return [
            'employee_id' => $this->employee_id,
            'salary_month' => $this->salary_month,

            'base_salary' => round($this->base_salary, 2),
            'hourly_amount' => round($this->hourly_amount, 2),
            'total_hours' => round($this->total_hours, 2),
            'commission_amount' => round($this->commission_amount, 2),
            'allowances_total' => round($this->allowances_total, 2),
            'overtime_hours' => round($this->overtime_hours, 2),
            'overtime_amount' => round($this->overtime_amount, 2),
            'bonus_amount' => round($this->bonus_amount, 2),
            'gross_salary' => round($this->gross_salary, 2),

            'absence_deduction' => round($this->absence_deduction, 2),
            'late_penalty' => round($this->late_penalty, 2),
            'loan_installment' => round($this->loan_installment, 2),
            'tax_deduction' => round($this->tax_deduction, 2),
            'insurance_deduction' => round($this->insurance_deduction, 2),
            'permission_deduction' => round($this->permission_deduction, 2),
            'other_deductions' => round($this->other_deductions, 2),
            'total_deductions' => round($this->total_deductions, 2),

            'net_salary' => round($this->net_salary, 2)
        ];
    }

    public function saveSalary($user_id) {
        try {
            $data = $this->getSalaryData();

            $stmt = $this->pdo->prepare("
                SELECT id FROM salary_payments
                WHERE employee_id = ? AND salary_month = ?
            ");
            $stmt->execute([$this->employee_id, $this->salary_month]);
            $existing = $stmt->fetch();

            if ($existing) {
                $this->savedSalaryId = (int)$existing['id'];
                $stmt = $this->pdo->prepare("
                    UPDATE salary_payments SET
                        base_salary = ?,
                        hourly_amount = ?,
                        total_hours = ?,
                        commission_amount = ?,
                        bonus_amount = ?,
                        overtime_hours = ?,
                        overtime_amount = ?,
                        deductions = ?,
                        net_salary = ?,
                        updated_at = NOW(),
                        updated_by = ?
                    WHERE employee_id = ? AND salary_month = ?
                ");
                $stmt->execute([
                    $data['base_salary'],
                    $data['hourly_amount'],
                    $data['total_hours'],
                    $data['commission_amount'],
                    $data['bonus_amount'],
                    $data['overtime_hours'],
                    $data['overtime_amount'],
                    $data['total_deductions'],
                    $data['net_salary'],
                    $user_id,
                    $this->employee_id,
                    $this->salary_month
                ]);
            } else {
                $payment_number = $this->generatePaymentNumber();
                $stmt = $this->pdo->prepare("
                    INSERT INTO salary_payments
                    (payment_number, employee_id, salary_month, base_salary, hourly_amount, total_hours,
                     commission_amount, bonus_amount, overtime_hours, overtime_amount, deductions, net_salary,
                     status, created_by, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?, NOW())
                ");
                $stmt->execute([
                    $payment_number,
                    $this->employee_id,
                    $this->salary_month,
                    $data['base_salary'],
                    $data['hourly_amount'],
                    $data['total_hours'],
                    $data['commission_amount'],
                    $data['bonus_amount'],
                    $data['overtime_hours'],
                    $data['overtime_amount'],
                    $data['total_deductions'],
                    $data['net_salary'],
                    $user_id
                ]);
                $this->savedSalaryId = (int)$this->pdo->lastInsertId();
            }

            // تسجيل تفاصيل العمولة في commission_calculations
            $this->saveCommissionCalculations();

            return ['success' => true, 'salary_data' => $data];
        } catch (Exception $e) {
            error_log("خطأ في حفظ الراتب: " . $e->getMessage());
            throw $e;
        }
    }

    private function saveCommissionCalculations() {
        if (empty($this->commissionDetails) || !$this->savedSalaryId) return;

        // حذف السجلات القديمة لنفس الشهر والموظف
        $stmt = $this->pdo->prepare("
            DELETE FROM commission_calculations
            WHERE employee_id = ? AND salary_month = ?
        ");
        $stmt->execute([$this->employee_id, $this->salary_month]);

        foreach ($this->commissionDetails as $detail) {
            $entries = $detail['entries'];
            if (empty($entries)) continue;

            if ($detail['source'] === 'doctor') {
                $commissionType = 'COLLECTED';
            } else {
                $commissionType = $entries[0]['commission_type'] ?? 'COLLECTED';
            }

            $totalBase = array_sum(array_column($entries, 'base_amount'));
            $totalCommission = $detail['total_commission'];

            // بناء تفاصيل JSON لكل قسم
            $deptData = [];
            foreach ($entries as $entry) {
                $items = [];
                if (!empty($entry['receipts_data'])) {
                    foreach (explode('|', $entry['receipts_data']) as $part) {
                        $seg = explode(':', $part, 4);
                        if (count($seg) >= 2) {
                            $items[] = [
                                'id' => (int)$seg[0],
                                'amount' => (float)$seg[1],
                                'patient' => $seg[2] ?? '',
                                'date' => $seg[3] ?? ''
                            ];
                        }
                    }
                } elseif (!empty($entry['procedures_data'])) {
                    foreach (explode('|', $entry['procedures_data']) as $part) {
                        $seg = explode(':', $part, 3);
                        if (count($seg) >= 2) {
                            $items[] = [
                                'id' => (int)$seg[0],
                                'price' => (float)$seg[1],
                                'patient' => $seg[2] ?? ''
                            ];
                        }
                    }
                }

                $deptEntry = [
                    'department_id' => $entry['department_id'],
                    'items' => $items
                ];
                if ($detail['source'] === 'doctor') {
                    $deptEntry['base_amount'] = $entry['base_amount'];
                    $deptEntry['commission_rate'] = $entry['commission_rate'];
                    $deptEntry['commission_amount'] = $entry['commission_amount'];
                } else {
                    $deptEntry['dept_value'] = $entry['dept_value'];
                    $deptEntry['dept_count'] = $entry['dept_count'];
                    $deptEntry['commission_rate'] = $entry['commission_rate'];
                    $deptEntry['commission_type'] = $entry['commission_type'];
                    $deptEntry['commission_amount'] = $entry['commission_amount'];
                }
                $deptData[] = $deptEntry;
            }

            $detailsJson = json_encode([
                'source' => $detail['source'],
                'departments' => $deptData
            ]);

            $stmt = $this->pdo->prepare("
                INSERT INTO commission_calculations
                (employee_id, salary_month, commission_type, base_amount, commission_rate, commission_amount, details, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $this->employee_id,
                $this->salary_month,
                $commissionType,
                round($totalBase, 2),
                round($entries[0]['commission_rate'], 2),
                round($totalCommission, 2),
                $detailsJson
            ]);
        }

        // تحديث doctor_revenues إذا كان مسار الطبيب
        foreach ($this->commissionDetails as $detail) {
            if ($detail['source'] !== 'doctor') continue;
            $stmt = $this->pdo->prepare("
                UPDATE doctor_revenues dr
                INNER JOIN receivables r ON dr.source_id = r.invoice_id AND dr.source_type = 'INVOICE'
                SET dr.is_paid = 1, dr.paid_in_salary_id = ?
                WHERE dr.doctor_id = ?
                AND r.payment_date BETWEEN ? AND ?
                AND r.status = 'COMPLETED'
                AND r.transaction_type = 'PAYMENT'
                AND dr.is_paid = 0
            ");
            $stmt->execute([
                $this->savedSalaryId,
                $this->employee_id,
                $this->salary_month,
                date('Y-m-t', strtotime($this->salary_month))
            ]);
        }
    }

    private function generatePaymentNumber() {
        $month = str_pad($this->month, 2, '0', STR_PAD_LEFT);
        $random = str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
        return "SAL-{$this->year}{$month}-{$random}";
    }
}
