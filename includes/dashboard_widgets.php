<?php
/**
 * includes/dashboard_widgets.php
 * منطق ويجات لوحة التحكم — مستقل وملتصق بالصلاحيات والدور.
 * ملاحظة: يُستخدم هذا الملف الجديد في داش بورد زيارات.php فقط (لا يُضاف إلى الملفات الموجودة).
 */
if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__));

if (!function_exists('dash_format_num')) {
    function dash_format_num($n, $d = 0) {
        $n = (float)($n ?? 0);
        if ($d > 0) return number_format($n, $d, '.', ',');
        return number_format(floor(abs($n)), 0, '.', ',') . ($n < 0 ? '' : '');
    }
}

/**
 * بناء سياق المستخدم للداش بورد (معرف الموظف، صلاحية العرض الكامل، الدور...).
 */
function dashboard_context() {
    global $pdo;
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $employeeId = null;
    $roleKey = strtolower($_SESSION['role_key'] ?? '');
    if (isset($_SESSION['employee_id']) ? $_SESSION['employee_id'] : false) {
        $employeeId = $_SESSION['employee_id'];
    }

    try {
        $stmt = $pdo->prepare("SELECT u.employee_id, r.role_key FROM users u LEFT JOIN roles r ON u.role_id = r.id WHERE u.id = ? AND u.is_active = 1");
        $stmt->execute([$uid]);
        $u = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($u) {
            $employeeId = $u['employee_id'] ?: $employeeId;
            $roleKey = strtolower($u['role_key'] ?? $roleKey);
        }
    } catch (Exception $e) {
        error_log("dashboard_context: " . $e->getMessage());
    }

    // الأدوار الإدارية أو الأنظمة التي ترى كل البيانات
    $viewAllRoles = ['super_admin','admin','accountant','receptionist','lab_manager','inventory_manager','patient_coordinator'];
    $isSuperAdmin = (strtolower($_SESSION['role_key'] ?? '') === 'super_admin' || $uid === 1);
    $canViewAll = (in_array($roleKey, $viewAllRoles) || empty($employeeId));

    return [
        'user_id'         => $uid,
        'employee_id'     => $employeeId ? (int)$employeeId : 0,
        'role_key'        => $roleKey,
        'can_view_all'    => $canViewAll,
        'is_super_admin'  => $isSuperAdmin,
        'today'           => date('Y-m-d'),
    ];
}

/**
 * صياغة عامل تصفية حسب الطبيب (للأدوار المقيدة) — يُرفق داخل WHERE.
 */
function dash_doctor_filter($ctx, $alias = null) {
    if ($ctx['can_view_all'] || !$ctx['employee_id']) return '';
    $col = $alias ? "$alias.doctor_id" : 'doctor_id';
    return " AND $col = " . (int)$ctx['employee_id'];
}

/* =========================================================================
   بيانات الويدجات (كل دالة محمية بـ try/catch وتعيد قيم افتراضية آمنة)
   ========================================================================= */

function dash_kpis($pdo, $ctx) {
    $k = [
        'total_patients'      => ['module'=>'patients','icon'=>'👥','label'=>'إجمالي المرضى النشطين','value'=>0,'color'=>'primary','href'=>'../patients/patients.php'],
        'new_patients_today'  => ['module'=>'patients','icon'=>'🆕','label'=>'مرضى جدد اليوم','value'=>0,'color'=>'success','href'=>'../patients/patients.php?filter=today'],
        'today_appointments'  => ['module'=>'appointments','icon'=>'📅','label'=>'مواعيد اليوم','value'=>0,'color'=>'info','href'=>'../appointments/appointments.php'],
        'my_patients'         => ['module'=>'patients','icon'=>'👤','label'=>'مرضاي (للطبيب)','value'=>0,'color'=>'primary','href'=>'../patients/patients.php'],
        'visits_to_complete'  => ['module'=>'visits','icon'=>'🏥','label'=>'زيارات بانتظار الإكمال','value'=>0,'color'=>'warning','href'=>'../visits/visits.php?status=IN_PROGRESS'],
        'waiting_list'        => ['module'=>'appointments','icon'=>'⏳','label'=>'قائمة الانتظار','value'=>0,'color'=>'secondary','href'=>'../appointments/appointments.php?tab=waiting'],
        'revenue_today'       => ['module'=>'financial','icon'=>'💰','label'=>'مبيعات اليوم','value'=>0,'color'=>'success','format'=>'money'],
        'outstanding'         => ['module'=>'financial','icon'=>'💸','label'=>'المتبقي غير المدفوع','value'=>0,'color'=>'danger','format'=>'money'],
        'low_stock'           => ['module'=>'inventory','icon'=>'⚠️','label'=>'مواد منخفضة المخزون','value'=>0,'color'=>'danger','href'=>'../inventory/inventory.php?filter=low_stock'],
        'active_prosthetics'  => ['module'=>'prosthetics','icon'=>'🦷','label'=>'طلبات تعويضات نشطة','value'=>0,'color'=>'info','href'=>'../lab/lab_requests.php?type=PROSTHETIC'],
        'my_commission'       => ['module'=>'visits','icon'=>'🤝','label'=>'عمولتي هذا الشهر','value'=>0,'color'=>'primary','format'=>'money'],
    ];

    $today = $ctx['today'];
    $emp = $ctx['employee_id'];
    $all = $ctx['can_view_all'];

    try {
        $k['total_patients']['value'] = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE is_active=1 AND deleted_at IS NULL AND status='ACTIVE'")->fetchColumn();
    } catch (Exception $e) { error_log('kpi total_patients: '.$e->getMessage()); }

    try {
        $k['new_patients_today']['value'] = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE DATE(created_at)='$today' AND deleted_at IS NULL")->fetchColumn();
    } catch (Exception $e) { error_log('kpi new_patients: '.$e->getMessage()); }

    if (!$all && $emp) {
        try {
            $k['my_patients']['value'] = canView('patients') ? (int)$pdo->query("SELECT COUNT(DISTINCT patient_id) FROM patient_visits WHERE doctor_id=$emp AND deleted_at IS NULL")->fetchColumn() : 0;
        } catch (Exception $e) { error_log('kpi my_patients: '.$e->getMessage()); }
    }

    try {
        $filt = $all || !$emp ? '' : " AND doctor_id=$emp";
        $k['today_appointments']['value'] = (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE appointment_date='$today' AND status IN ('SCHEDULED','CONFIRMED','IN_PROGRESS') AND deleted_at IS NULL $filt")->fetchColumn();
    } catch (Exception $e) { error_log('kpi today_appointments: '.$e->getMessage()); }

    try {
        $filt = $all || !$emp ? '' : " AND doctor_id=$emp";
        $k['visits_to_complete']['value'] = (int)$pdo->query("SELECT COUNT(*) FROM patient_visits WHERE visit_date='$today' AND status IN ('IN_PROGRESS','CHECKED_IN') AND deleted_at IS NULL $filt")->fetchColumn();
    } catch (Exception $e) { error_log('kpi visits_to_complete: '.$e->getMessage()); }

    if (canView('appointments')) {
        try {
            $k['waiting_list']['value'] = (int)$pdo->query("SELECT COUNT(*) FROM appointment_waiting_list WHERE status='WAITING' AND DATE(created_at)='$today'")->fetchColumn();
        } catch (Exception $e) { error_log('kpi waiting_list: '.$e->getMessage()); }
    }

    if (canView('financial') || canView('invoices')) {
        try {
            $r = $pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE invoice_date='$today' AND status NOT IN ('CANCELLED','DRAFT')")->fetchColumn();
            $k['revenue_today']['value'] = (float)$r;
        } catch (Exception $e) { error_log('kpi revenue_today: '.$e->getMessage()); }
        try {
            $k['outstanding']['value'] = (float)$pdo->query("SELECT COALESCE(SUM(remaining_amount),0) FROM invoices WHERE remaining_amount>0 AND status='ISSUED'")->fetchColumn();
        } catch (Exception $e) { error_log('kpi outstanding: '.$e->getMessage()); }
    }

    if (canView('inventory')) {
        try {
            $k['low_stock']['value'] = (int)$pdo->query("SELECT COUNT(*) FROM inventory_items WHERE (current_stock <= reorder_level OR current_stock<=0) AND is_active=1 AND deleted_at IS NULL")->fetchColumn();
        } catch (Exception $e) { error_log('kpi low_stock: '.$e->getMessage()); }
    }

    if (canView('prosthetics') || canView('lab')) {
        try {
            $filt = $all || !$emp ? '' : " AND doctor_id=$emp";
            $k['active_prosthetics']['value'] = (int)$pdo->query("SELECT COUNT(*) FROM lab_requests WHERE request_type='PROSTHETIC' AND status NOT IN ('DELIVERED','CANCELLED','REJECTED') AND deleted_at IS NULL $filt")->fetchColumn();
        } catch (Exception $e) { error_log('kpi prosthetics: '.$e->getMessage()); }
    }

    if ($emp && (canView('visits') || canView('financial'))) {
        try {
            $k['my_commission']['value'] = (float)$pdo->query("SELECT COALESCE(SUM(commission_amount),0) FROM doctor_revenues WHERE doctor_id=$emp AND DATE(revenue_date) = DATE_FORMAT(CURDATE(),'%Y-%m-01')")->fetchColumn();
        } catch (Exception $e) { error_log('kpi my_commission: '.$e->getMessage()); }
    }

    // hide KPIs the role isn't permitted to see
    $out = [];
    foreach ($k as $key => $item) {
        if (!canView($item['module'])) continue;
        if (in_array($key, ['my_patients','my_commission','visits_to_complete','today_appointments']) && !$emp && !$all) { $item['value']=0; }
        $out[$key] = $item;
    }
    return $out;
}

function dash_appointments_today($pdo, $ctx, $n = 8) {
    $list = [];
    if (!canView('appointments')) return $list;
    try {
        $filt = $ctx['can_view_all'] || !$ctx['employee_id'] ? '' : ' AND a.doctor_id = '.$ctx['employee_id'];
        $rows = $pdo->query("SELECT a.id,a.appointment_time,a.status,a.appointment_type,p.first_name,p.father_name,p.last_name,TRIM(CONCAT(d.first_name,' ',d.last_name)) AS dname
            FROM appointments a JOIN patients p ON a.patient_id=p.id LEFT JOIN employees d ON a.doctor_id=d.id
            WHERE a.appointment_date='".$ctx['today']."' AND a.deleted_at IS NULL $filt
            ORDER BY a.appointment_time LIMIT $n")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $list[] = $r;
    } catch (Exception $e) { error_log('dash_appointments_today: '.$e->getMessage()); }
    return $list;
}

function dash_waiting_count($pdo, $ctx) {
    if (!canView('appointments')) return 0;
    if (empty($ctx['employee_id'])) return 0;
    try {
        $sql = "SELECT COUNT(*) FROM appointment_waiting_list wl
            WHERE wl.status='WAITING' AND wl.doctor_id = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$ctx['employee_id']]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) { error_log('dash_waiting_count: '.$e->getMessage()); return 0; }
}

function dash_visits_daily_counts($pdo, $ctx) {
    $s = ['completed'=>0,'incomplete'=>0];
    if (empty($ctx['employee_id']) || !(canView('visits'))) return $s;
    $today = $ctx['today'];
    $emp = $ctx['employee_id'];
    try {
        // مكتملة اليوم
        $s['completed'] = (int)$pdo->query("SELECT COUNT(*) FROM patient_visits
            WHERE visit_date='$today' AND status='COMPLETED' AND doctor_id=$emp AND deleted_at IS NULL")->fetchColumn();
        // غير مكتملة اليوم (SCHEDULED, IN_PROGRESS, CONFIRMED)
        $s['incomplete'] = (int)$pdo->query("SELECT COUNT(*) FROM patient_visits
            WHERE visit_date='$today' AND status IN ('SCHEDULED','IN_PROGRESS','CONFIRMED') AND doctor_id=$emp AND deleted_at IS NULL")->fetchColumn();
    } catch (Exception $e) { error_log('dash_visits_daily_counts: '.$e->getMessage()); }
    return $s;
}

function dash_visits_to_complete($pdo, $ctx, $n = 8) {
    $list = [];
    if (!canView('visits')) return $list;
    try {
        $filt = $ctx['can_view_all'] || !$ctx['employee_id'] ? '' : ' AND v.doctor_id = '.$ctx['employee_id'];
        $list = $pdo->query("SELECT v.id,v.visit_type,p.first_name,p.last_name,v.checkin_time,TRIM(CONCAT(d.first_name,' ',d.last_name)) AS dname
            FROM patient_visits v JOIN patients p ON v.patient_id=p.id
            LEFT JOIN employees d ON v.doctor_id=d.id
            WHERE v.visit_date='".$ctx['today']."' AND v.status IN ('IN_PROGRESS','CHECKED_IN') AND v.deleted_at IS NULL $filt
            ORDER BY v.checkin_time LIMIT $n")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { error_log('dash_visits_to_complete: '.$e->getMessage()); }
    return $list;
}

function dash_waiting_list($pdo, $ctx, $n = 8) {
    $list = [];
    if (!canView('appointments')) return $list;
    try {
        $where = "WHERE wl.status='WAITING'";
        $params = [];
        // تصفية قائمة الانتظار حسب المستخدم
        if (!($ctx['can_view_all'] ?? false) && !empty($ctx['employee_id'])) {
            $where .= " AND wl.doctor_id = ?";
            $params[] = $ctx['employee_id'];
        }
        $sql = "SELECT wl.id,wl.patient_id,p.first_name,p.last_name,p.mobile,s.service_name,TRIM(CONCAT(d.first_name,' ',d.last_name)) AS dname
            FROM appointment_waiting_list wl
            JOIN patients p ON wl.patient_id=p.id
            LEFT JOIN services s ON wl.service_id=s.id
            LEFT JOIN employees d ON wl.doctor_id=d.id
            $where
            ORDER BY wl.created_at LIMIT $n";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { error_log('dash_waiting_list: '.$e->getMessage()); }
    return $list;
}

function dash_financial_summary($pdo, $ctx) {
    $s = ['today_collected'=>0,'today_sales'=>0,'outstanding'=>0,'month_sales'=>0,'month_collected'=>0];
    if (!(canView('financial') || canView('invoices'))) return $s;
    $today = $ctx['today'];
    $mstart = date('Y-m-01');
    try {
        $s['today_sales'] = (float)$pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE invoice_date='$today' AND status NOT IN ('CANCELLED','DRAFT')")->fetchColumn();
    } catch (Exception $e) { error_log('fin today_sales: '.$e->getMessage()); }
    try {
        $pay = $pdo->query("SHOW COLUMNS FROM invoice_payments LIKE 'payment_date'");
        $hasCol = $pay && $pay->fetch();
    } catch (Exception $e) { $hasCol = false;}
    try {
        if ($hasCol) {
            $s['today_collected'] = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM invoice_payments WHERE DATE(payment_date)='$today'")->fetchColumn();
        } else {
            $s['today_collected'] = (float)$pdo->query("SELECT COALESCE(SUM(paid_amount),0) FROM invoices WHERE invoice_date='$today' AND status NOT IN ('CANCELLED','DRAFT')")->fetchColumn();
        }
    } catch (Exception $e) { error_log('fin today_collected: '.$e->getMessage()); }
    try {
        $s['outstanding'] = (float)$pdo->query("SELECT COALESCE(SUM(remaining_amount),0) FROM invoices WHERE remaining_amount>0 AND status='ISSUED'")->fetchColumn();
    } catch (Exception $e) { error_log('fin outstanding: '.$e->getMessage()); }
    try { $s['month_sales'] = (float)$pdo->query("SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE invoice_date>='$mstart' AND invoice_date<='$today' AND status NOT IN ('CANCELLED','DRAFT')")->fetchColumn(); }
    catch (Exception $e) {}
    try {
        if ($hasCol) { $s['month_collected'] = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM invoice_payments WHERE payment_date>='$mstart' AND payment_date<='$today' AND cancelled_at IS NULL")->fetchColumn(); }
        else { $s['month_collected'] = (float)$pdo->query("SELECT COALESCE(SUM(paid_amount),0) FROM invoices WHERE invoice_date>='$mstart' AND invoice_date<='$today' AND status NOT IN ('CANCELLED','DRAFT')")->fetchColumn(); }
    } catch (Exception $e) {}
    return $s;
}

function dash_revenue_trend($pdo, $ctx, $days = 30) {
    // الإيرادات = المبالغ المقبوضة من بداية الشهر الحالي (كل يوم بيوميه)
    $series = [];
    if (!(canView('financial') || canView('invoices') || canView('receivables'))) return $series;
    try {
        $employeeWhere = "";
        $params = [];
        if (!($ctx['can_view_all'] ?? false) && !empty($ctx['employee_id'])) {
            $employeeWhere = " AND pv.doctor_id = ?";
            $params[] = $ctx['employee_id'];
        }
        $monthStart = date('Y-m-01');
        // التحصيل النقدي: payments (INCOMING) + receivables (PAYMENT/ADVANCE) غير مربوطة
        $sql = "SELECT DATE(p.payment_date) AS d, COALESCE(SUM(p.amount_in_base_currency),0) AS amt
            FROM payments p
            LEFT JOIN patient_visits pv ON pv.id = p.visit_id
            WHERE p.direction = 'INCOMING'
              AND p.status = 'COMPLETED'
              AND p.deleted_at IS NULL
              AND DATE(p.payment_date) >= '$monthStart'
              $employeeWhere
            GROUP BY DATE(p.payment_date)
            UNION ALL
            SELECT DATE(r.payment_date) AS d, COALESCE(SUM(r.amount_in_usd),0)
            FROM receivables r
            LEFT JOIN patient_visits pv ON pv.id = r.visit_id
            WHERE r.status = 'COMPLETED'
              AND r.deleted_at IS NULL
              AND r.payment_id IS NULL
              AND r.transaction_type IN ('PAYMENT','ADVANCE')
              AND DATE(r.payment_date) >= '$monthStart'
              $employeeWhere
            GROUP BY DATE(r.payment_date)
            ORDER BY d";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $d = str_pad((int)substr($r['d'], 8), 2, '0', STR_PAD_LEFT);
            $m = str_pad((int)substr($r['d'], 5, 2), 2, '0', STR_PAD_LEFT);
            $key = "$m-$d";
            $series[$key] = ($series[$key] ?? 0) + (float)$r['amt'];
        }
        // Generate day-by-day data for current month
        $out = []; $monthDays = cal_days_in_month(CAL_GREGORIAN, date('m'), date('Y'));
        for ($d = 1; $d <= $monthDays; $d++) {
            $dd = str_pad($d, 2, '0', STR_PAD_LEFT);
            $mm = date('m');
            $key = "$mm-$dd";
            $out[$key] = $series[$key] ?? 0;
        }
    } catch (Exception $e) { error_log('dash_revenue_trend: '.$e->getMessage()); }
    return $out;
}

function dash_commission_trend($pdo, $ctx, $days = 30) {
    // عمولة الطبيب خلال 30 يوم الماضية (من جدول doctor_revenues)
    $series = [];
    if (!($ctx['employee_id'])) return $series;
    if (!(canView('visits') || canView('financial'))) return $series;
    try {
        $where = "";
        $params = [];
        if (!($ctx['can_view_all'] ?? false) && !empty($ctx['employee_id'])) {
            $where = " AND doctor_id = ?";
            $params[] = $ctx['employee_id'];
        }
        $sql = "SELECT DATE(revenue_date) AS d, COALESCE(SUM(commission_amount),0) AS cnt
            FROM doctor_revenues
            WHERE revenue_date >= CURDATE() - INTERVAL $days DAY
              $where
            GROUP BY DATE(revenue_date) ORDER BY d";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $dd = str_pad((int)substr($r['d'], 8), 2, '0', STR_PAD_LEFT);
            $mm = str_pad((int)substr($r['d'], 5, 2), 2, '0', STR_PAD_LEFT);
            $key = "$mm-$dd";
            $series[$key] = ($series[$key] ?? 0) + (float)$r['cnt'];
        }
    } catch (Exception $e) { error_log('dash_commission_trend: '.$e->getMessage()); }
    $out = []; $d = date('Y-m-d');
    for ($i=$days-1; $i>=0; $i--) {
        $dd = str_pad($i+1, 2, '0', STR_PAD_LEFT); // sequential days
        $mm = date('m');
        $key = "$mm-$dd";
        $out[$key] = $series[$key] ?? 0;
    }
    return $out;
}

function dash_sales_trend($pdo, $ctx, $days = 30) {
    // المبيعات = عدد الزيارات المكتملة (وليس الفواتير)
    $series = [];
    if (!canView('visits')) return $series;
    try {
        $where = "";
        $params = [];
        if (!($ctx['can_view_all'] ?? false) && !empty($ctx['employee_id'])) {
            $where = " AND v.doctor_id = ?";
            $params[] = $ctx['employee_id'];
        }
        $sql = "SELECT DATE(v.visit_date) AS d, COUNT(*) AS cnt
            FROM patient_visits v
            WHERE v.visit_date >= CURDATE() - INTERVAL $days DAY
              AND v.status IN ('COMPLETED','IN_PROGRESS')
              AND v.deleted_at IS NULL
              $where
            GROUP BY DATE(v.visit_date) ORDER BY d";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $series[substr($r['d'],5)] = (int)$r['cnt'];
    } catch (Exception $e) { error_log('dash_sales_trend: '.$e->getMessage()); }
    $out = []; $d = date('Y-m-d');
    for ($i=$days-1; $i>=0; $i--) {
        $dd = date('m-d', strtotime("$d -$i days"));
        $out[$dd] = $series[$dd] ?? 0;
    }
    return $out;
}

function dash_patients_trend($pdo, $ctx, $days = 30) {
    $series = [];
    if (!canView('patients')) return $series;
    try {
        $where = "";
        $params = [];
        if (!($ctx['can_view_all'] ?? false) && !empty($ctx['employee_id'])) {
            // مرضى الطبيب فقط (مرضى لهم زيارات مع هذا الطبيب)
            $where = " AND v.doctor_id = ?";
            $params[] = $ctx['employee_id'];
        }
        $sql = "SELECT DATE(p.created_at) AS d, COUNT(DISTINCT p.id) AS cnt
            FROM patients p
            LEFT JOIN patient_visits v ON v.patient_id = p.id
            WHERE p.created_at >= CURDATE() - INTERVAL $days DAY
              AND p.deleted_at IS NULL
              $where
            GROUP BY DATE(p.created_at) ORDER BY d";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $series[substr($r['d'],5)] = (int)$r['cnt'];
    } catch (Exception $e) { error_log('dash_patients_trend: '.$e->getMessage()); }
    $out = []; $d = date('Y-m-d');
    for ($i=$days-1; $i>=0; $i--) {
        $dd = date('m-d', strtotime("$d -$i days"));
        $out[$dd] = $series[$dd] ?? 0;
    }
    return $out;
}

function dash_inventory_alerts($pdo, $ctx, $n = 8) {
    $list = [];
    if (!canView('inventory')) return $list;
    try {
        $list = $pdo->query("SELECT id,item_name,item_name_ar,current_stock,reorder_level FROM inventory_items
            WHERE (current_stock <= reorder_level OR current_stock <= 0) AND is_active=1 AND deleted_at IS NULL
            ORDER BY current_stock ASC LIMIT $n")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { error_log('dash_inventory_alerts: '.$e->getMessage()); }
    return $list;
}

function dash_doctor_stats($pdo, $ctx) {
    $s = ['commission'=>0,'commission_week'=>0,'my_patients'=>0,'appointments'=>0];
    if (!$ctx['employee_id']) return $s;
    if (!(canView('visits') || canView('financial'))) return $s;
    $emp = $ctx['employee_id'];
    try {
        $s['commission'] = (float)$pdo->query("SELECT COALESCE(SUM(commission_amount),0) FROM doctor_revenues WHERE doctor_id=$emp AND revenue_date >= DATE_FORMAT(CURDATE(),'%Y-%m-01')")->fetchColumn();
    } catch (Exception $e) {}
    try {
        $s['commission_week'] = (float)$pdo->query("SELECT COALESCE(SUM(commission_amount),0) FROM doctor_revenues WHERE doctor_id=$emp AND revenue_date >= CURDATE() - INTERVAL 7 DAY")->fetchColumn();
    } catch (Exception $e) {}
    try {
        $s['my_patients'] = (int)$pdo->query("SELECT COUNT(DISTINCT patient_id) FROM patient_visits WHERE doctor_id=$emp AND deleted_at IS NULL")->fetchColumn();
    } catch (Exception $e) {}
    try {
        $filt = $ctx['can_view_all'] ? '' : " AND doctor_id=$emp";
        $s['appointments'] = (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE appointment_date='".$ctx['today']."' AND status IN ('SCHEDULED','CONFIRMED','IN_PROGRESS') AND deleted_at IS NULL $filt")->fetchColumn();
    } catch (Exception $e) {}
    return $s;
}

function dash_recent_activity($pdo, $ctx, $n = 8) {
    $list = [];
    if (!($ctx['is_super_admin'] || canView('audit_log'))) return $list;
    try {
        $list = $pdo->query("SELECT id,user_id,action,table_name,created_at FROM audit_log ORDER BY id DESC LIMIT $n")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { error_log('dash_recent_activity: '.$e->getMessage()); }
    return $list;
}

function dash_telegram_status($pdo) {
    $st = ['enabled'=>false,'configured'=>false,'webhook_url'=>'','username'=>'','token'=>'','poll_offset'=>0];
    try {
        // إعدادات بوت التيليكرام المحفوظة في جدول system_settings
        $tk = (string)$pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='bot_telegram_token'")->fetchColumn();
        $offset = (int)$pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='bot_poll_offset'")->fetchColumn();
        $st['configured'] = $tk !== '';
        $st['enabled'] = $st['configured'];
        $st['token'] = $tk;
        $st['poll_offset'] = $offset;
        $st['webhook_url'] = defined('TELEGRAM_WEBHOOK_URL') ? TELEGRAM_WEBHOOK_URL : 'https://app.becenter.co/pages/ai_reminder/webhook.php';
        if ($tk !== '') {
            // كاش محلي 15 دقيقة + مهلة قصيرة: الاستدعاء المتزامن لـ Telegram
            // كان يجمّد تحميل الداشبورد كاملاً على الاستضافة المشتركة
            $cacheFile = __DIR__ . '/../cache/tg_me_' . md5($tk) . '.json';
            $username = null;
            if (is_file($cacheFile) && (time() - (int)filemtime($cacheFile)) < 900) {
                $username = json_decode((string)@file_get_contents($cacheFile), true);
            }
            if ($username === null) {
                $tgCtx = stream_context_create(['http' => [
                    'method' => 'GET', 'timeout' => 2.0, 'ignore_errors' => true,
                    'header' => "User-Agent: MMC-ClinicFlow\r\n",
                ]]);
                $me = @file_get_contents('https://api.telegram.org/bot'.$tk.'/getMe', false, $tgCtx);
                if ($me) {
                    $j = json_decode($me, true);
                    if (!empty($j['result']['username'])) {
                        $username = $j['result']['username'];
                        @file_put_contents($cacheFile, json_encode($username));
                    } else {
                        $username = '';
                        @file_put_contents($cacheFile, '""');
                    }
                } else {
                    // فشل الشبكة: خزّن نتيجة فارغة مؤقتاً لتجنب تعليق كل تحميل صفحة
                    $username = '';
                    @file_put_contents($cacheFile, '""');
                }
            }
            if ($username) $st['username'] = $username;
        }
    } catch (Exception $e) {
        error_log('dash_telegram_status: '.$e->getMessage());
    }
    return $st;
}

/* =========================================================================
   مساعدات عرض (تُستدعى من dashboard.php)
   ========================================================================= */

function dash_money($n) {
    return number_format((float)$n, 2, '.', ',') . ' ' . ($_SESSION['currency'] ?? 'USD');
}

function dash_kpi_card($item) {
    $val = $item['value'];
    if (isset($item['format']) && $item['format']==='money') $val = dash_money($val);
    elseif (!is_numeric($val)) $val = dash_format_num($val);
    else $val = dash_format_num($val);
    $href = $item['href'] ?? 'javascript:void(0)';
    echo '<div class="kpi-card">';
    echo '<a href="'.$href.'" class="kpi-card-body d-flex align-items-center text-decoration-none">';
    echo '<span class="kpi-icon me-3" style="background:var(--primary-dark,#4A331C);color:var(--icon-color,var(--secondary,#D4AF37));font-size:1.6rem;border:1px solid var(--icon-color,var(--secondary,#D4AF37))">'.$item['icon'].'</span>';
    echo '<div class="flex-grow-1">';
    echo '<div class="kpi-label text-muted small">'.htmlspecialchars($item['label']).'</div>';
    echo '<div class="kpi-value fw-bold mb-0">'.htmlspecialchars((string)$val, ENT_QUOTES).'</div>';
    echo '</div></a></div>';
}

function dash_e($s){ return htmlspecialchars($s, ENT_QUOTES); }
function dash_e2($s){ return dash_e($s); } // alias
function dash_translate_status($s){
    $t = ['SCHEDULED'=>'مجدول','CONFIRMED'=>'مؤكد','IN_PROGRESS'=>'قيد التنفيذ','CHECKED_IN'=>'تم الدخول','COMPLETED'=>'مكتمل','CANCELLED'=>'ملغي','NO_SHOW'=>'غياب','DRAFT'=>'مسودة'];
    return $t[$s] ?? $s;
}
function dash_translate_visit_type($s){
    $t = ['APPOINTMENT'=>'موعد','WALK_IN'=>'بدون موعد','FOLLOW_UP'=>'متابعة'];
    return $t[$s] ?? $s;
}
function dash_translate_appointment_type($s){
    $t = ['NEW'=>'جديد','FOLLOW_UP'=>'متابعة','CHECKUP'=>'فحص','EMERGENCY'=>'طارئ'];
    return $t[$s] ?? $s;
}
/**
 * تنسيق الوقت بصيغة 12 ساعة عربية (11:30 ص) — يقبل TIME أو DATETIME.
 */
function dash_time12($t){
    if (empty($t)) return '';
    $ts = strtotime($t);
    if (!$ts) return htmlspecialchars((string)$t, ENT_QUOTES);
    return date('g:i', $ts) . ' ' . (date('a', $ts) === 'am' ? 'ص' : 'م');
}
/**
 * صنف شارة الحالة الملائمة لـ Bootstrap subtle badges.
 */
function dash_status_badge_class($s){
    switch ($s) {
        case 'SCHEDULED':   return 'info-subtle';
        case 'CONFIRMED':   return 'primary-subtle';
        case 'IN_PROGRESS': return 'warning-subtle';
        case 'COMPLETED':   return 'success-subtle';
        case 'CANCELLED':   return 'danger-subtle';
        default:            return 'secondary-subtle';
    }
}

/**
 * بداية باندل ويدجة (مربع شبه-شفاف).
 */
function dash_panel_open($title, $icon = '', $module = '', $link = '') {
    if ($module && !canView($module)) return false;
    echo '<div class="db-panel card mb-3">';
    echo '<div class="db-panel-header card-header bg-white d-flex align-items-center justify-content-between">';
    echo '<h5 class="mb-0"><span class="me-2">'.($icon ?: '📊').'</span>'.htmlspecialchars($title).'</h5>';
    if ($link) echo '<a href="'.$link.'" class="badge bg-light text-dark text-decoration-none">عرض الكل</a>';
    echo '</div>';
    echo '<div class="card-body db-panel-body">';
    return true;
}

function dash_panel_close() {
    echo '</div></div>';
}

function dash_bar_chart($series, $height = 90) {
    $max = max($series) ?: 1;
    echo '<div class="db-chart d-flex align-items-end gap-1" style="height:'.$height.'px">';
    foreach ($series as $day => $v) {
        $h = ($v/$max)*($height-10);
        echo '<div class="flex-column flex-grow-1 text-center">';
        echo '<div class="bg-primary bg-opacity-25 rounded" style="height:'.$h.'px"></div>';
        echo '<small class="text-muted">'.htmlspecialchars($day).'</small>';
        echo '</div>';
    }
    echo '</div>';
}

?>
