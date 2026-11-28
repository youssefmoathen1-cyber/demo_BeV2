<?php
require_once '../../config/config.php';
require_once '../../includes/helpers.php';
require_once '../../includes/PayrollCalculator.php';

if (session_status() === PHP_SESSION_NONE) session_start();

if (!hasPermission('payroll', 'allow_edit')) {
    $_SESSION['error'] = 'ليس لديك صلاحية';
    header('Location: index.php');
    exit;
}

$month = $_GET['month'] ?? date('Y-m');
$start_date = $month . '-01';

try {
    $stmt = $pdo->prepare("SELECT id FROM employees WHERE deleted_at IS NULL AND employment_status = 'ACTIVE'");
    $stmt->execute();
    $employees = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $calculated = 0;
    $errors = 0;

    foreach ($employees as $emp_id) {
        try {
            $calculator = new PayrollCalculator($pdo, $emp_id, $start_date);
            $calculator->calculate();
            $calculator->saveSalary($_SESSION['user_id']);
            $calculated++;
        } catch (Exception $e) {
            error_log("خطأ في حساب راتب الموظف $emp_id: " . $e->getMessage());
            $errors++;
        }
    }

    $_SESSION['success'] = "تم حساب $calculated رواتب بنجاح" . ($errors > 0 ? " ($errors أخطاء)" : "");
} catch (Exception $e) {
    $_SESSION['error'] = 'خطأ في حساب الرواتب: ' . $e->getMessage();
}

header("Location: payroll.php?month=$month");
exit;
