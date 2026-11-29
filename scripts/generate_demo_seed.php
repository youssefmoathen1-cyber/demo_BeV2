<?php
/**
 * MMC ClinicFlow — Demo seed generator
 * ---------------------------------------------------------------
 * يبني بيانات تجريبية متوافقة مع سوريا (إدلب) داخل قاعدة فارغة:
 *   - 12 مريضاً + 50 إجراءً طبياً
 *   - فواتير + سندات قبض (RCP) + دفعات تحت الحساب (ADV)
 *   - توزيع الدفعات (ExADV) + مرتجعات (REF)
 *   - سندات صرف (DSB) + اعتمادات + مصروفات تشغيلية
 *   - الفترة: 2026-11-01 → 2026-11-28
 *
 * الاستخدام:
 *   php scripts/generate_demo_seed.php
 * المتغيرات: DEMO_DB (افتراضي becenter_demo)، SOURCE_DB (افتراضي becenter01)
 */
declare(strict_types=1);

$target = getenv('DEMO_DB') ?: 'becenter_demo';
$source = getenv('SOURCE_DB') ?: 'becenter01';
$user   = getenv('DB_USER') ?: 'root';
$pass   = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';

function db(string $name, string $user, string $pass): PDO
{
    $pdo = new PDO("mysql:host=localhost;dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

$pdo = db($target, $user, $pass);

/** إدراج صف مع تهريب أسماء الأعمدة */
function insert(PDO $pdo, string $table, array $data): int
{
    $cols = array_keys($data);
    $quoted = array_map(static fn($c) => '`' . str_replace('`', '``', $c) . '`', $cols);
    $marks = array_fill(0, count($cols), '?');
    $sql = 'INSERT INTO `' . $table . '` (' . implode(',', $quoted) . ') VALUES (' . implode(',', $marks) . ')';
    $st = $pdo->prepare($sql);
    $st->execute(array_values($data));
    return (int)$pdo->lastInsertId();
}

function update(PDO $pdo, string $table, int $id, array $data): void
{
    $sets = [];
    foreach (array_keys($data) as $c) {
        $sets[] = '`' . $c . '`=?';
    }
    $sql = 'UPDATE `' . $table . '` SET ' . implode(',', $sets) . ' WHERE id=?';
    $st = $pdo->prepare($sql);
    $st->execute([...array_values($data), $id]);
}

function existsColumn(PDO $pdo, string $table, string $col): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
    $st->execute([$table, $col]);
    return (int)$st->fetchColumn() > 0;
}

echo "== MMC Demo seed ==\n";

// ------------------------------------------------------------------
// 0) تفريغ الجداول التي ستُملأ (قاعدة Demo جديدة دائماً)
// ------------------------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$clear = [
    'invoice_payments', 'invoice_items', 'invoices', 'visit_procedures', 'visit_services',
    'patient_visits', 'patient_teeth', 'patient_credits', 'patient_credit_consumptions',
    'receivables', 'payments', 'disbursements', 'disbursement_approvals',
    'operating_expenses', 'accounting_entries', 'cash_closings', 'patients', 'employees', 'users', 'audit_logs',
    'roles', 'role_permissions', 'modules', 'departments', 'services',
    'payment_methods', 'payment_types', 'expense_categories', 'salary_systems',
    'shifts', 'system_settings', 'branches', 'currencies', 'exchange_rates',
    'teeth', 'laboratories', 'suppliers', 'invoice_number_sequence',
];
foreach ($clear as $t) {
    try { $pdo->exec("TRUNCATE TABLE `$t`"); } catch (Throwable $e) { /* جدول غير موجود */ }
}

// ------------------------------------------------------------------
// 1) البيانات المرجعية (نفس أقسام النظام) من قاعدة المصدر
// ------------------------------------------------------------------
$master = [
    'roles', 'role_permissions', 'modules', 'departments', 'services',
    'payment_methods', 'payment_types', 'expense_categories', 'salary_systems',
    'shifts', 'system_settings', 'branches', 'currencies', 'exchange_rates',
    'teeth', 'laboratories', 'suppliers',
];
foreach ($master as $t) {
    $pdo->exec("INSERT INTO `$target`.`$t` SELECT * FROM `$source`.`$t`");
    echo "  master: $t\n";
}

// تعقيم إعدادات النظام: لا أسرار ولا بيانات اتصال حقيقية في النسخة التجريبية
$demoSettings = [
    'system_name' => 'MMC Demo',
    'system_name_ar' => 'نظام MMC التجريبي',
    'clinic_name' => 'MMC Demo Dental Center',
    'clinic_name_ar' => 'مركز إدلب التجريبي لطب الأسنان',
    'clinic_address' => 'سوريا - إدلب - وسط المدينة',
    'clinic_address_ar' => 'سوريا - إدلب - وسط المدينة',
    'clinic_city' => 'إدلب',
    'clinic_city_ar' => 'إدلب',
    'clinic_email' => 'demo@mmc-demo.local',
    'clinic_phone' => '+963 900 000 000',
    'clinic_mobile' => '+963 900 000 000',
    'clinic_website' => 'demo.local',
    'email_from' => 'demo@mmc-demo.local',
    'email_from_name' => 'النسخة التجريبية',
    'bot_telegram_token' => '',
    'bot_telegram_admin_chat_id' => '',
    'bot_telegram_bot_username' => 'demo_bot',
    'bot_webhook_secret' => 'demo_webhook_secret_change_me',
    'bot_webhook_url' => 'https://example.invalid/webhook.php',
    'bot_whatsapp_token' => '',
    'bot_whatsapp_number' => '+963 900 000 000',
    'bot_whatsapp_number_baileys' => '+963 900 000 000',
    'bot_whatsapp_number_cloud' => '+963 900 000 000',
    'bot_whatsapp_phone_id' => '',
    'bot_whatsapp_webhook_verify' => 'demo_wa_verify_change_me',
    'bot_ai_api_key' => '',
    'bot_gateway_token' => 'demo_gateway_token_change_me',
];
$settingStmt = $pdo->prepare('UPDATE system_settings SET setting_value=? WHERE setting_key=?');
foreach ($demoSettings as $key => $value) {
    $settingStmt->execute([$value, $key]);
}

// ------------------------------------------------------------------
// 2) الموظفون (نسخ صفوف حقيقية ثم تعريبها كبيانات تجريبية)
// ------------------------------------------------------------------
$pdo->exec("INSERT INTO employees SELECT * FROM `$source`.employees WHERE id IN (3,4,26,8,9)");
$employeeUpdates = [
    3  => ['employee_number' => 'DEM-DOC-01', 'employee_code' => 'DEMDOC01', 'first_name' => 'سامر', 'last_name' => 'حداد', 'full_name_ar' => 'د. سامر حداد', 'specialization' => 'Dentistry', 'specialization_ar' => 'طب الأسنان', 'device_user_id' => null, 'profile_photo' => null, 'telegram_chat_id' => null, 'email' => 'doctor1@demo.local', 'phone' => '+963933000001'],
    4  => ['employee_number' => 'DEM-DOC-02', 'employee_code' => 'DEMDOC02', 'first_name' => 'رنا', 'last_name' => 'سليمان', 'full_name_ar' => 'د. رنا سليمان', 'specialization' => 'Dentistry', 'specialization_ar' => 'طب الأسنان', 'device_user_id' => null, 'profile_photo' => null, 'telegram_chat_id' => null, 'email' => 'doctor2@demo.local', 'phone' => '+963933000002'],
    26 => ['employee_number' => 'DEM-DOC-03', 'employee_code' => 'DEMDOC03', 'first_name' => 'فادي', 'last_name' => 'ناصر', 'full_name_ar' => 'د. فادي ناصر', 'specialization' => 'Dentistry', 'specialization_ar' => 'طب الأسنان', 'device_user_id' => null, 'profile_photo' => null, 'telegram_chat_id' => null, 'email' => 'doctor3@demo.local', 'phone' => '+963933000003'],
    8  => ['employee_number' => 'DEM-REC-01', 'employee_code' => 'DEMREC01', 'first_name' => 'لمى', 'last_name' => 'مصطفى', 'full_name_ar' => 'لمى مصطفى', 'employee_type' => 'RECEPTIONIST', 'device_user_id' => null, 'profile_photo' => null, 'telegram_chat_id' => null, 'email' => 'reception@demo.local', 'phone' => '+963933000004'],
    9  => ['employee_number' => 'DEM-ACC-01', 'employee_code' => 'DEMACC01', 'first_name' => 'رائد', 'last_name' => 'خليل', 'full_name_ar' => 'رائد خليل', 'employee_type' => 'ADMIN', 'device_user_id' => null, 'profile_photo' => null, 'telegram_chat_id' => null, 'email' => 'accountant@demo.local', 'phone' => '+963933000005'],
];
foreach ($employeeUpdates as $id => $data) {
    update($pdo, 'employees', $id, $data + ['created_by' => 1, 'updated_by' => 1, 'is_active' => 1]);
}

// ------------------------------------------------------------------
// 3) المستخدمون (كلمة المرور: Demo@2026)
// ------------------------------------------------------------------
$hash = password_hash('Demo@2026', PASSWORD_BCRYPT);
$users = [
    ['username' => 'demo_admin', 'full_name' => 'مدير النسخة التجريبية', 'role_id' => 1, 'employee_id' => null],
    ['username' => 'demo_doctor1', 'full_name' => 'د. سامر حداد', 'role_id' => 3, 'employee_id' => 3],
    ['username' => 'demo_doctor2', 'full_name' => 'د. رنا سليمان', 'role_id' => 3, 'employee_id' => 4],
    ['username' => 'demo_doctor3', 'full_name' => 'د. فادي ناصر', 'role_id' => 3, 'employee_id' => 26],
    ['username' => 'demo_reception', 'full_name' => 'لمى مصطفى', 'role_id' => 5, 'employee_id' => 8],
    ['username' => 'demo_accountant', 'full_name' => 'رائد خليل', 'role_id' => 6, 'employee_id' => 9],
];
$uid = [];
foreach ($users as $u) {
    $uid[$u['username']] = insert($pdo, 'users', [
        'username' => $u['username'], 'password' => $hash, 'full_name' => $u['full_name'],
        'role_id' => $u['role_id'], 'employee_id' => $u['employee_id'], 'email' => $u['username'] . '@demo.local',
        'phone' => '+963933000000', 'is_active' => 1, 'must_change_password' => 0,
        'login_attempts' => 0, 'language' => 'ar', 'timezone' => 'Asia/Damascus', 'style_name' => 'glass',
        'created_by' => 1, 'updated_by' => 1, 'notes' => 'حساب تجريبي — كلمة المرور Demo@2026',
    ]);
}
foreach ([3 => 2, 4 => 3, 26 => 4, 8 => 5, 9 => 6] as $empId => $userId) {
    update($pdo, 'employees', $empId, ['user_id' => $userId]);
}

// ------------------------------------------------------------------
// 4) المرضى — أسماء ومدن سورية (إدلب ومحيطها)
// ------------------------------------------------------------------
$patients = [
    ['أحمد', 'محمد', 'الخطيب', 'M', '1990-03-12', 'إدلب', 'مدينة إدلب - حي الروضة'],
    ['فاطمة', 'حسن', 'الحميدي', 'F', '1995-07-25', 'إدلب', 'سراقب - شارع الوحدة'],
    ['محمد', 'عبد الله', 'العلي', 'M', '1985-11-02', 'معرة النعمان', 'معرة النعمان - الحي الصناعي'],
    ['سارة', 'إبراهيم', 'الشريف', 'F', '2001-01-18', 'إدلب', 'أريحا - وسط المدينة'],
    ['خالد', 'مصطفى', 'المصري', 'M', '1978-05-30', 'جسر الشغور', 'جسر الشغور - حي النهر'],
    ['ريم', 'أحمد', 'العبد الله', 'F', '1993-09-14', 'إدلب', 'كفر نبل - الشارع الرئيسي'],
    ['يوسف', 'سليمان', 'الراشد', 'M', '1988-02-08', 'خان شيخون', 'خان شيخون - حي الأندلس'],
    ['مريم', 'يوسف', 'سليمان', 'F', '1997-12-21', 'إدلب', 'بنش - قرب الجامع الكبير'],
    ['عمر', 'محمد', 'الدبس', 'M', '1969-08-05', 'الدانا', 'الدانا - شارع النفق'],
    ['هالة', 'عبد الرزاق', 'قاسم', 'F', '1990-04-17', 'إدلب', 'تفتناز - الحي الغربي'],
    ['بلال', 'حسن', 'الحسن', 'M', '2003-06-11', 'حارم', 'حارم - وسط البلدة'],
    ['نور الدين', 'أحمد', 'الأسود', 'M', '1982-10-29', 'إدلب', 'البارة - طريق إدلب'],
];
$cities = array_column($patients, 5);
$patientIds = [];
foreach ($patients as $i => $p) {
    [$first, $father, $last, $gender, $dob, $city, $address] = $p;
    $gender = $gender === 'M' ? 'MALE' : 'FEMALE';
    $day = 1 + ($i * 2) % 27;
    $patientIds[] = insert($pdo, 'patients', [
        'patient_number' => 'PAT-2026-' . str_pad((string)($i + 1), 5, '0', STR_PAD_LEFT),
        'first_name' => $first, 'father_name' => $father, 'last_name' => $last,
        'national_id' => 'SY' . (1000000 + 13579 * ($i + 1)),
        'date_of_birth' => $dob,
        'gender' => $gender,
        'blood_type' => ['A+', 'B+', 'O+', 'AB+'][$i % 4],
        'phone' => '+96393' . str_pad((string)(1000000 + 1111 * ($i + 1)), 7, '0', STR_PAD_LEFT),
        'mobile' => '+96393' . str_pad((string)(2000000 + 1111 * ($i + 1)), 7, '0', STR_PAD_LEFT),
        'address' => $address, 'city' => $city,
        'emergency_contact_name' => $father . ' ' . $last,
        'emergency_contact_phone' => '+96393' . str_pad((string)(3000000 + 1111 * ($i + 1)), 7, '0', STR_PAD_LEFT),
        'medical_history' => $i % 3 === 0 ? 'لا يوجد تاريخ مرضي مهم' : 'حساسية بسيطة للبنسلين',
        'allergies' => $i % 3 === 0 ? 'لا يوجد' : 'بنسلين',
        'current_medications' => 'لا يوجد',
        'occupation' => ['مهندس', 'معلمة', 'تاجر', 'طالبة', 'عامل', 'ربة منزل'][$i % 6],
        'marital_status' => $i % 4 === 0 ? 'SINGLE' : 'MARRIED',
        'status' => 'ACTIVE', 'is_active' => 1,
        'created_by' => 5, 'updated_by' => 5,
        'created_at' => "2026-11-{$day} 09:15:00",
    ]);
}

// ------------------------------------------------------------------
// 5) أسنان المرضى (FDI 11-48) — مطلوب لربط الإجراءات
// ------------------------------------------------------------------
$toothRows = $pdo->query('SELECT id, fdi_code FROM teeth WHERE tooth_type="PERMANENT" ORDER BY display_order')->fetchAll();
$patientTeeth = [];
foreach ($patientIds as $pi => $pid) {
    foreach ($toothRows as $t) {
        $status = (($pi + (int)$t['fdi_code']) % 19 === 0) ? 'MISSING' : 'EXISTS';
        $id = insert($pdo, 'patient_teeth', [
            'patient_id' => $pid, 'tooth_id' => (int)$t['id'], 'tooth_status' => $status,
            'initial_status' => $status, 'created_at' => '2026-11-01 08:00:00',
        ]);
        $patientTeeth[$pid][$t['fdi_code']] = $id;
    }
}

// ------------------------------------------------------------------
// 6) الزيارات (14 زيارة) — 1 نوفمبر إلى 28 نوفمبر 2026
// ------------------------------------------------------------------
$visitDates = ['02','03','04','06','07','09','10','12','13','16','18','21','24','27'];
$complaints = [
    'ألم في الضرس العلوي الأيمن', 'نزيف لثوي عند التنظيف', 'ألم حاد في الأضراس السفلية',
    'تبيض الأسنان', 'فحص دوري وتنظيف', 'حشو ضرس سابق', 'ألم بعد خلع ضرس',
    'تلبيسة زيركون', 'تقويم وتقليح', 'التهاب لثة', 'سحب عصب', 'إعادة تركيب تاج',
    'فحص شامل للأسنان', 'ألم في الفك السفلي',
];
$visitIds = [];
$visitPatient = [];
$visitDateByIndex = [];
foreach ($visitDates as $i => $d) {
    $pid = $patientIds[$i % count($patientIds)];
    $doctor = [3, 4, 26][$i % 3];
    $visitIds[] = insert($pdo, 'patient_visits', [
        'visit_number' => 'VISIT-2026-' . str_pad((string)($i + 1), 4, '0', STR_PAD_LEFT),
        'patient_id' => $pid, 'doctor_id' => $doctor, 'department_id' => 1,
        'visit_date' => "2026-11-{$d}",
        'checkin_time' => "2026-11-{$d} 09:00:00",
        'checkout_time' => "2026-11-{$d} 10:30:00",
        'visit_type' => $i % 4 === 0 ? 'WALK_IN' : 'APPOINTMENT',
        'status' => 'COMPLETED',
        'chief_complaint' => $complaints[$i],
        'diagnosis' => 'تسوس عميق / التهاب لثة — تمت المعالجة',
        'treatment_plan' => 'إجراء سريري مع متابعة بعد أسبوعين',
        'notes' => 'زيارة تجريبية — عيادة إدلب',
        'created_by' => 5,
        'created_at' => "2026-11-{$d} 09:00:00",
    ]);
    $visitPatient[] = $pid;
    $visitDateByIndex[] = $d;
}

// ------------------------------------------------------------------
// 7) 50 إجراءً طبياً موزّعة على الزيارات
// ------------------------------------------------------------------
$serviceIds = [1, 2, 3, 4, 5, 7, 8, 9, 11, 12, 13, 14, 15];
$services = [];
foreach ($pdo->query('SELECT id, service_name_ar, price FROM services WHERE id IN (' . implode(',', $serviceIds) . ')') as $s) {
    $services[$s['id']] = $s;
}
$fdiCodes = array_column($toothRows, 'fdi_code');
$perVisit = [4, 3, 4, 3, 4, 4, 3, 4, 4, 3, 4, 4, 3, 3]; // = 50
$proceduresByVisit = [];
$procSeq = 0;
foreach ($perVisit as $vi => $count) {
    $pid = $visitPatient[$vi];
    $d = $visitDateByIndex[$vi];
    $doctor = [3, 4, 26][$vi % 3];
    for ($k = 0; $k < $count; $k++) {
        $serviceId = $serviceIds[($vi * 3 + $k) % count($serviceIds)];
        $svc = $services[$serviceId];
        $fdi = $fdiCodes[($vi * 5 + $k * 2) % count($fdiCodes)];
        $ptId = $patientTeeth[$pid][$fdi];
        $price = (float)$svc['price'];
        $hour = 9 + intdiv($k, 3);
        $min = ($k % 3) * 15;
        $time = sprintf('%02d:%02d:00', $hour, $min);
        $requires = in_array($serviceId, [2, 11, 15], true) ? 1 : 0;
        $id = insert($pdo, 'visit_procedures', [
            'visit_id' => $visitIds[$vi], 'service_id' => $serviceId, 'doctor_id' => $doctor,
            'procedure_date' => "2026-11-{$d} {$time}",
            'tooth_number' => $fdi, 'patient_tooth_id' => $ptId,
            'quadrant' => (int)$fdi[0] === 1 ? 'UR' : ((int)$fdi[0] === 2 ? 'UL' : ((int)$fdi[0] === 4 ? 'LR' : 'LL')),
            'quantity' => 1, 'unit_price' => $price, 'total_price' => $price,
            'discount_percentage' => 0, 'discount_amount' => 0, 'final_price' => $price,
            'currency' => 'USD',
            'clinical_notes' => $svc['service_name_ar'] . ' — السن ' . $fdi . ' — تم التنفيذ دون مضاعفات',
            'status' => 'COMPLETED', 'requires_followup' => $requires,
            'suggested_followup_days' => $requires ? 14 : null,
            'is_billed' => 1, 'start_time' => $time,
            'end_time' => sprintf('%02d:%02d:00', $hour, min($min + 15, 59)),
            'duration_minutes' => 15, 'created_by' => 5,
            'created_at' => "2026-11-{$d} {$time}",
        ]);
        $proceduresByVisit[$vi][] = ['id' => $id, 'service' => (int)$serviceId, 'name' => $svc['service_name_ar'], 'price' => $price, 'tooth' => $fdi];
        $procSeq++;
    }
}
echo "  procedures: {$procSeq}\n";

// ------------------------------------------------------------------
// 8) الفواتير + بنودها
// ------------------------------------------------------------------
$payPlan = [
    [1.0, 'CASH'], [1.0, 'MOBILE_WALLET'], [0.5, 'CASH'], [1.0, 'BANK_TRANSFER'],
    [0.0, null], [1.0, 'CASH'], [0.6, 'MOBILE_WALLET'], [1.0, 'CASH'],
    [0.4, 'BANK_TRANSFER'], [1.0, 'CASH'], [0.0, null], [1.0, 'MOBILE_WALLET'],
    [0.7, 'CASH'], [1.0, 'CASH'],
];
$invoices = [];
foreach ($proceduresByVisit as $vi => $procs) {
    $total = 0.0;
    foreach ($procs as $pr) { $total += $pr['price']; }
    $paid = round($total * $payPlan[$vi][0], 2);
    $remain = round($total - $paid, 2);
    $status = $remain <= 0 ? 'PAID' : ($paid > 0 ? 'PARTIAL' : 'ISSUED');
    $d = $visitDateByIndex[$vi];
    $invId = insert($pdo, 'invoices', [
        'invoice_number' => 'INV-2026-' . str_pad((string)($vi + 1), 6, '0', STR_PAD_LEFT),
        'patient_id' => $visitPatient[$vi], 'visit_id' => $visitIds[$vi],
        'invoice_date' => "2026-11-{$d}", 'due_date' => "2026-11-" . str_pad((string)(min((int)$d + 14, 28)), 2, '0', STR_PAD_LEFT),
        'subtotal' => $total, 'tax_amount' => 0, 'discount_amount' => 0,
        'total_amount' => $total, 'paid_amount' => $paid, 'remaining_amount' => $remain,
        'is_paid' => $remain <= 0 ? 1 : 0, 'currency' => 'USD', 'status' => $status,
        'direction' => 'INCOMING', 'notes' => 'فاتورة تجريبية — زيارة ' . ($vi + 1),
        'created_by' => 6, 'updated_by' => 6, 'created_at' => "2026-11-{$d} 10:35:00",
    ]);
    foreach ($procs as $pr) {
        insert($pdo, 'invoice_items', [
            'invoice_id' => $invId, 'service_id' => $pr['service'],
            'item_description' => $pr['name'], 'item_description_ar' => $pr['name'],
            'quantity' => 1, 'unit_price' => $pr['price'], 'total_price' => $pr['price'],
            'js_tooth' => $pr['tooth'], 'currency' => 'USD',
            'created_by' => 6, 'updated_by' => 6, 'created_at' => "2026-11-{$d} 10:36:00",
        ]);
    }
    $invoices[] = ['id' => $invId, 'patient' => $visitPatient[$vi], 'day' => $d,
        'total' => $total, 'paid' => $paid, 'remaining' => $remain, 'method' => $payPlan[$vi][1]];
}

// ------------------------------------------------------------------
// 9) سندات القبض (PAYMENT) + دفعات تحت الحساب (ADVANCE)
// ------------------------------------------------------------------
$rcpSeq = 0;
$advSeq = 0;
$receivablePayments = [];
foreach ($invoices as $i => $inv) {
    if ($inv['paid'] <= 0) continue;
    $rcpSeq++;
    $rid = insert($pdo, 'receivables', [
        'receipt_number' => 'RCP-2026-' . str_pad((string)$rcpSeq, 6, '0', STR_PAD_LEFT),
        'invoice_id' => $inv['id'], 'invoice_number' => 'INV-2026-' . str_pad((string)($i + 1), 6, '0', STR_PAD_LEFT),
        'patient_id' => $inv['patient'], 'doctor_id' => [3, 4, 26][$i % 3],
        'amount_paid' => $inv['paid'], 'paid_currency' => 'USD', 'exchange_rate' => 1,
        'amount_in_usd' => $inv['paid'], 'amount_in_invoice_currency' => $inv['paid'],
        'transaction_type' => 'PAYMENT', 'payment_method' => $inv['method'], 'method_id' => $inv['method'] === 'CASH' ? 1 : ($inv['method'] === 'MOBILE_WALLET' ? 6 : 4),
        'payment_date' => "2026-11-{$inv['day']}", 'status' => 'COMPLETED',
        'notes' => 'سند قبض — تسديد فاتورة ' . ($i + 1),
        'is_fully_paid' => $inv['remaining'] <= 0 ? 1 : 0,
        'remaining_after_payment' => $inv['remaining'],
        'created_by' => 6, 'updated_by' => 6, 'created_at' => "2026-11-{$inv['day']} 11:00:00",
    ]);
    $receivablePayments[] = ['id' => $rid, 'amount' => $inv['paid'], 'day' => $inv['day'],
        'patient' => $inv['patient'], 'invoice' => $inv['id'], 'type' => 'PAYMENT',
        'number' => 'RCP-2026-' . str_pad((string)$rcpSeq, 6, '0', STR_PAD_LEFT), 'method' => $inv['method']];
    insert($pdo, 'invoice_payments', [
        'invoice_id' => $inv['id'], 'amount' => $inv['paid'], 'currency' => 'USD',
        'exchange_rate' => 1, 'amount_in_invoice_currency' => $inv['paid'],
        'payment_method' => $inv['method'], 'payment_date' => "2026-11-{$inv['day']}",
        'notes' => 'سند قبض تجريبي', 'created_by' => 6,
    ]);
}

$advances = [];
$advAmounts = [100, 150, 80, 200, 120, 60];
$advDays = ['05', '08', '11', '15', '19', '23'];
foreach ($advAmounts as $i => $amt) {
    $rcpSeq++;
    $advSeq++;
    $advNo = 'ADV-2026-' . str_pad((string)$advSeq, 6, '0', STR_PAD_LEFT);
    $rcpNo = 'RCP-2026-' . str_pad((string)$rcpSeq, 6, '0', STR_PAD_LEFT);
    $rid = insert($pdo, 'receivables', [
        'receipt_number' => $rcpNo, 'advance_number' => $advNo,
        'patient_id' => $patientIds[$i], 'amount_paid' => $amt, 'paid_currency' => 'USD',
        'exchange_rate' => 1, 'amount_in_usd' => $amt, 'amount_in_invoice_currency' => $amt,
        'transaction_type' => 'ADVANCE', 'payment_method' => 'CASH', 'method_id' => 1,
        'payment_date' => "2026-11-{$advDays[$i]}", 'status' => 'COMPLETED',
        'notes' => 'دفعة تحت الحساب — رصيد دائن للمريض (سوريا - إدلب)',
        'created_by' => 6, 'updated_by' => 6, 'created_at' => "2026-11-{$advDays[$i]} 12:00:00",
    ]);
    $creditId = insert($pdo, 'patient_credits', [
        'patient_id' => $patientIds[$i], 'credit_usd' => $amt, 'original_currency' => 'USD',
        'original_amount' => $amt, 'original_rate' => 1, 'source_receipt_id' => $rid,
        'status' => 'ACTIVE', 'remaining_usd' => $amt, 'created_by' => 6,
        'created_at' => "2026-11-{$advDays[$i]} 12:00:00",
    ]);
    $advances[] = ['id' => $rid, 'credit' => $creditId, 'amount' => $amt, 'day' => $advDays[$i],
        'patient' => $patientIds[$i], 'advance' => $advNo, 'receipt' => $rcpNo];
    $receivablePayments[] = ['id' => $rid, 'amount' => $amt, 'day' => $advDays[$i],
        'patient' => $patientIds[$i], 'invoice' => null, 'type' => 'ADVANCE',
        'number' => $rcpNo, 'method' => 'CASH'];
}

// ------------------------------------------------------------------
// 10) توزيع الدفعات تحت الحساب (ExADV) على فواتير مستحقة
// ------------------------------------------------------------------
$exTargets = [2, 4, 6, 8, 10, 12];
$exSeq = 0;
foreach ($advances as $i => $adv) {
    $target = $invoices[$exTargets[$i]];
    $applied = min((float)$adv['amount'], (float)$target['remaining']);
    if ($applied <= 0) continue;
    $exSeq++;
    $exNo = 'ExADV-2026-' . str_pad((string)$exSeq, 6, '0', STR_PAD_LEFT);
    $rid = insert($pdo, 'receivables', [
        'receipt_number' => $exNo, 'advance_number' => $adv['advance'],
        'invoice_id' => $target['id'],
        'invoice_number' => 'INV-2026-' . str_pad((string)($exTargets[$i] + 1), 6, '0', STR_PAD_LEFT),
        'patient_id' => $adv['patient'], 'amount_paid' => $applied, 'paid_currency' => 'USD',
        'exchange_rate' => 1, 'amount_in_usd' => $applied, 'amount_in_invoice_currency' => $applied,
        'transaction_type' => 'ExADV', 'payment_method' => 'CASH', 'method_id' => 1,
        'payment_date' => "2026-11-" . str_pad((string)(min((int)$adv['day'] + 1, 28)), 2, '0', STR_PAD_LEFT),
        'status' => 'COMPLETED', 'notes' => 'توزيع الدفعة تحت الحساب ' . $adv['advance'] . ' على الفاتورة',
        'created_by' => 6, 'updated_by' => 6,
    ]);
    insert($pdo, 'patient_credit_consumptions', [
        'patient_credit_id' => $adv['credit'], 'patient_id' => $adv['patient'],
        'invoice_id' => $target['id'], 'receivable_id' => $rid, 'amount_usd' => $applied,
        'created_by' => 6, 'created_at' => '2026-11-28 10:00:00',
    ]);
    $left = round((float)$adv['amount'] - $applied, 2);
    update($pdo, 'patient_credits', $adv['credit'], [
        'remaining_usd' => $left, 'status' => $left <= 0 ? 'CONSUMED' : 'PARTIAL', 'updated_by' => 6,
    ]);
    $newPaid = round((float)$target['paid'] + $applied, 2);
    $newRemain = round((float)$target['total'] - $newPaid, 2);
    update($pdo, 'invoices', $target['id'], [
        'paid_amount' => $newPaid, 'remaining_amount' => $newRemain,
        'is_paid' => $newRemain <= 0 ? 1 : 0,
        'status' => $newRemain <= 0 ? 'PAID' : 'PARTIAL', 'updated_by' => 6,
    ]);
    $receivablePayments[] = ['id' => $rid, 'amount' => $applied, 'day' => $adv['day'],
        'patient' => $adv['patient'], 'invoice' => $target['id'], 'type' => 'ExADV',
        'number' => $exNo, 'method' => 'CASH'];
}

// ------------------------------------------------------------------
// 11) سندات الصرف (Disbursements) + الاعتمادات + المصروفات
// ------------------------------------------------------------------
$disbursements = [
    ['OPERATING_EXPENSE', 2, null, null, 'إيجار العيادة - شهر نوفمبر', 350, 'CASH', '03'],
    ['OPERATING_EXPENSE', 1, null, null, 'فاتورة الكهرباء', 120, 'CASH', '06'],
    ['OPERATING_EXPENSE', 5, null, null, 'مستلزمات طبية (حشو، قفازات)', 85, 'CASH', '10'],
    ['OPERATING_EXPENSE', 9, null, null, 'اشتراك الإنترنت', 60, 'BANK_TRANSFER', '14'],
    ['OPERATING_EXPENSE', 10, null, null, 'موظفات النظافة', 45, 'CASH', '20'],
    ['SUPPLIER_PAYMENT', 5, null, 1, 'دفع مستحق لمورد المختبر', 200, 'BANK_TRANSFER', '12'],
    ['SUPPLIER_PAYMENT', 5, null, 2, 'دفع مستحق لمورد المستلزمات', 175, 'BANK_TRANSFER', '18'],
    ['SUPPLIER_PAYMENT', 5, null, 3, 'دفع مستحق للمختبر', 90, 'CASH', '25'],
    ['PATIENT_REFUND', null, $patientIds[6], null, 'مرتجع نقدي للمريض', 25, 'CASH', '22'],
    ['PATIENT_REFUND', null, $patientIds[10], null, 'مرتجع نقدي للمريض', 40, 'CASH', '26'],
    ['SALARY_PAYMENT', 3, null, null, 'راتب جزئي — طبيب', 800, 'BANK_TRANSFER', '27'],
    ['SALARY_PAYMENT', 3, null, null, 'راتب جزئي — موظفة استقبال', 600, 'BANK_TRANSFER', '28'],
];
$disbIds = [];
$refSeq = 0;
foreach ($disbursements as $i => $d) {
    [$type, $cat, $pid, $supplier, $desc, $amount, $method, $day] = $d;
    $no = 'DSB-2026-' . str_pad((string)($i + 1), 6, '0', STR_PAD_LEFT);
    $did = insert($pdo, 'disbursements', [
        'voucher_number' => $no, 'voucher_type' => $type,
        'patient_id' => $pid, 'supplier_id' => $supplier,
        'employee_id' => $type === 'SALARY_PAYMENT' ? (3 + $i - 10) : null,
        'expense_category_id' => $cat,
        'beneficiary' => $pid ? 'مريض — مسترجع' : ($supplier ? 'مورد رقم ' . $supplier : 'مصروفات العيادة'),
        'amount' => $amount, 'currency' => 'USD', 'exchange_rate' => 1,
        'amount_in_base_currency' => $amount, 'payment_method' => $method,
        'voucher_date' => "2026-11-{$day}", 'description' => $desc,
        'notes' => 'سند صرف تجريبي — عيادة إدلب', 'status' => 'PAID',
        'requested_by' => 6, 'approved_by' => 1, 'approved_at' => "2026-11-{$day} 09:00:00",
        'gm_approved_by' => 1, 'gm_approved_at' => "2026-11-{$day} 10:00:00",
        'paid_by' => 1, 'paid_at' => "2026-11-{$day} 11:00:00",
        'created_by' => 6, 'updated_by' => 1, 'created_at' => "2026-11-{$day} 08:00:00",
    ]);
    $disbIds[] = $did;
    $legacyTable = '';
    $legacyId = null;
    insert($pdo, 'disbursement_approvals', [
        'disbursement_id' => $did, 'level' => 'ACCOUNTANT', 'action' => 'APPROVED',
        'user_id' => 6, 'note' => 'تمت المراجعة المحاسبية', 'acted_at' => "2026-11-{$day} 09:00:00",
        'created_at' => "2026-11-{$day} 09:00:00",
    ]);
    insert($pdo, 'disbursement_approvals', [
        'disbursement_id' => $did, 'level' => 'GENERAL_MANAGER', 'action' => 'APPROVED',
        'user_id' => 1, 'note' => 'اعتماد المدير العام', 'acted_at' => "2026-11-{$day} 10:00:00",
        'created_at' => "2026-11-{$day} 10:00:00",
    ]);
    if ($type === 'OPERATING_EXPENSE') {
        $oeId = insert($pdo, 'operating_expenses', [
            'expense_number' => 'EXP-202611' . str_pad((string)($i + 1), 5, '0', STR_PAD_LEFT),
            'expense_category_id' => $cat, 'expense_date' => "2026-11-{$day}",
            'amount' => $amount, 'amount_in_base_currency' => $amount, 'currency' => 'USD',
            'payment_method' => $method === 'BANK_TRANSFER' ? 'BANK_TRANSFER' : 'CASH',
            'description' => $desc, 'notes' => 'مرتبط بسند الصرف ' . $no,
            'approval_status' => 'APPROVED', 'accrual_type' => 'CURRENT',
            'disbursement_id' => $did, 'created_by' => 6, 'updated_by' => 1,
            'created_at' => "2026-11-{$day} 08:00:00",
        ]);
        $legacyTable = 'operating_expenses';
        $legacyId = $oeId;
    }
    if ($type === 'PATIENT_REFUND') {
        $refSeq++;
        $rno = 'REF-2026-' . str_pad((string)$refSeq, 6, '0', STR_PAD_LEFT);
        $rid = insert($pdo, 'receivables', [
            'receipt_number' => $rno, 'disbursement_id' => $did, 'patient_id' => $pid,
            'amount_paid' => $amount, 'paid_currency' => 'USD', 'exchange_rate' => 1,
            'amount_in_usd' => $amount, 'transaction_type' => 'REFUND',
            'payment_method' => 'CASH', 'method_id' => 1, 'payment_date' => "2026-11-{$day}",
            'status' => 'COMPLETED', 'notes' => 'مرتجع نقدي — ' . $desc,
            'created_by' => 6, 'updated_by' => 6,
        ]);
        $receivablePayments[] = ['id' => $rid, 'amount' => $amount, 'day' => $day,
            'patient' => $pid, 'invoice' => null, 'type' => 'REFUND',
            'number' => $rno, 'method' => 'CASH', 'outgoing' => true, 'disbursement' => $did];
        $legacyTable = 'receivables';
        $legacyId = $rid;
    }
    if ($type === 'SUPPLIER_PAYMENT') {
        $legacyTable = 'suppliers';
        $legacyId = $supplier;
    }
    if ($type === 'SALARY_PAYMENT') {
        $legacyTable = 'employees';
        $legacyId = 3 + $i - 10;
    }

    // قيد محاسبي متوازن لكل سند صرف (مدين المصروف / دائن النقد)
    foreach (['DEBIT', 'CREDIT'] as $entryType) {
        insert($pdo, 'accounting_entries', [
            'reference_type' => 'DISBURSEMENT', 'reference_id' => $did,
            'amount' => $amount, 'entry_type' => $entryType,
            'description' => $entryType === 'DEBIT'
                ? ("مدين سند الصرف {$no} — " . $desc)
                : ("دائن سند الصرف {$no} — النقد / البنك"),
            'entry_date' => "2026-11-{$day}", 'created_by' => 6, 'updated_by' => 1,
            'created_at' => "2026-11-{$day} 11:00:00",
        ]);
    }
    update($pdo, 'disbursements', $did, ['legacy_table' => $legacyTable, 'legacy_id' => $legacyId]);
}

// ------------------------------------------------------------------
// 12) نظام الدفعات الموحّد (payments) — مزامنة مع سندات القبض
// ------------------------------------------------------------------
$inSeq = 0;
$outSeq = 0;
foreach ($receivablePayments as $rp) {
    $outgoing = !empty($rp['outgoing']);
    $no = $outgoing
        ? 'PAY-OUT-202611-' . str_pad((string)(++$outSeq), 5, '0', STR_PAD_LEFT)
        : 'PAY-IN-202611-' . str_pad((string)(++$inSeq), 5, '0', STR_PAD_LEFT);
    $typeId = $rp['type'] === 'ADVANCE' ? 31 : ($rp['type'] === 'ExADV' ? 32 : ($outgoing ? 34 : 1));
    $paymentRowId = insert($pdo, 'payments', [
        'payment_number' => $no, 'receivable_id' => $rp['id'], 'payment_type_id' => $typeId,
        'disbursement_id' => $rp['disbursement'] ?? null,
        'direction' => $outgoing ? 'OUTGOING' : 'INCOMING',
        'source_type' => 'PATIENT', 'source_id' => $rp['patient'],
        'destination_type' => 'CASH', 'amount' => $rp['amount'], 'amount_in_usd' => $rp['amount'],
        'currency' => 'USD', 'exchange_rate' => 1, 'exchange_rate_to_invoice' => 1,
        'amount_in_base_currency' => $rp['amount'], 'amount_in_invoice_currency' => $rp['amount'],
        'invoice_id' => $rp['invoice'], 'invoice_number' => $rp['invoice'] ? ('INV-2026-' . str_pad((string)$rp['invoice'], 6, '0', STR_PAD_LEFT)) : null,
        'payment_method' => $rp['method'] === 'MOBILE_WALLET' ? 'Syriatel Cash' : $rp['method'],
        'payment_date' => "2026-11-{$rp['day']}",
        'receipt_number' => $rp['number'], 'status' => 'COMPLETED',
        'approval_status' => 'APPROVED',
        'notes' => 'حركة مالية تجريبية — ' . $rp['type'], 'created_by' => 6, 'updated_by' => 1,
        'created_at' => "2026-11-{$rp['day']} 11:30:00",
    ]);
    // ربط السند بحركته حتى لا يُحصب مرتين في التقارير المالية
    update($pdo, 'receivables', $rp['id'], ['payment_id' => $paymentRowId]);
}

// ------------------------------------------------------------------
// 13) عدادات الترقيم (حتى تبقى الأرقام الجديدة صحيحة)
// ------------------------------------------------------------------
$seqs = [
    'INV_invoices' => count($invoices),
    'RCP_receipts' => $rcpSeq,
    'ADV_receipts' => $advSeq,
    'ExADV_receipts' => $exSeq,
    'EXC_receipts' => 0,
    'REF_receivables' => $refSeq,
];
foreach ($seqs as $key => $val) {
    insert($pdo, 'invoice_number_sequence', [
        'table_name' => $key, 'year' => 2026, 'last_number' => $val,
        'created_at' => '2026-11-28 12:00:00', 'updated_at' => '2026-11-28 12:00:00',
    ]);
}

// ------------------------------------------------------------------
// 14) سجل التدقيق
// ------------------------------------------------------------------
if (existsColumn($pdo, 'audit_logs', 'ip_address')) {
    foreach ([['CREATE', 'patients'], ['CREATE', 'patient_visits'], ['CREATE', 'invoices'], ['CREATE', 'receivables'], ['APPROVE', 'disbursements']] as $i => $log) {
        insert($pdo, 'audit_logs', [
            'action' => $log[0], 'table_name' => $log[1], 'record_id' => $i + 1,
            'user_id' => $i < 2 ? 5 : 6, 'ip_address' => '127.0.0.1',
            'new_values' => json_encode(['demo' => true, 'date' => '2026-11-28'], JSON_UNESCAPED_UNICODE),
            'created_at' => '2026-11-28 12:00:00',
        ]);
    }
}

// إقفالات الصندوق للأيام الثلاثة الأخيرة التي فيها حركات
foreach (['26', '27', '28'] as $dayPart) {
    $day = "2026-11-{$dayPart}";
    $cnt = $pdo->prepare("SELECT
        (SELECT COUNT(*) FROM receivables WHERE DATE(payment_date)=? AND deleted_at IS NULL) +
        (SELECT COUNT(*) FROM disbursements WHERE voucher_date=? AND deleted_at IS NULL AND status='PAID') +
        (SELECT COUNT(*) FROM operating_expenses WHERE expense_date=? AND deleted_at IS NULL AND approval_status='APPROVED')");
    $cnt->execute([$day, $day, $day]);
    if (!(int)$cnt->fetchColumn()) continue;
    $q = $pdo->prepare("SELECT COALESCE(SUM(amount_in_usd),0) FROM receivables
        WHERE DATE(payment_date)=? AND deleted_at IS NULL AND status='COMPLETED'
          AND transaction_type IN ('PAYMENT','ADVANCE')
          AND id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)");
    $q->execute([$day]);
    $in = (float)$q->fetchColumn();
    $q = $pdo->prepare("SELECT COALESCE(SUM(amount_in_base_currency),0) FROM disbursements
        WHERE voucher_date=? AND deleted_at IS NULL AND status='PAID'");
    $q->execute([$day]);
    $out = (float)$q->fetchColumn();
    $net = round($in - $out, 2);
    insert($pdo, 'cash_closings', [
        'closing_date' => $day, 'status' => 'CLOSED', 'opening_balance' => 0,
        'expected_in' => $in, 'expected_out' => $out, 'expected_net' => $net,
        'counted_total' => $net, 'variance' => 0, 'closing_balance' => $net,
        'notes' => 'إقفال تجريبي — نسخة إدلب', 'created_by' => 1, 'closed_by' => 1, 'closed_at' => $day . ' 23:59:00',
    ]);
}

$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

echo "  patients: " . count($patientIds) . "\n";
echo "  visits: " . count($visitIds) . "\n";
echo "  procedures: {$procSeq}\n";
echo "  invoices: " . count($invoices) . "\n";
echo "  receipts(PAYMENT+ADVANCE): {$rcpSeq}, advances: {$advSeq}, ExADV: {$exSeq}, refunds: {$refSeq}\n";
echo "  disbursements: " . count($disbIds) . "\n";
echo "  unified payments: " . (count($receivablePayments)) . "\n";
echo "== تم إنشاء البيانات التجريبية بنجاح ==\n";
