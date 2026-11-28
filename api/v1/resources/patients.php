<?php
// api/v1/resources/patients.php
/**
 * موارد المرضى لـ API v1 — قراءة فقط
 * توقيع المعالج الموحد: fn(PDO $pdo, array $routeParams, array $query, array $ctx): [int $code, array $body]
 */

function api_patients_list($pdo, array $routeParams, array $query, array $ctx): array
{
    [$page, $perPage, $offset] = api_pagination($query);

    $where = [];
    $args  = [];

    // بحث اختياري بالاسم المركب أو رقم الملف أو الهاتفين
    $q = trim((string)($query['q'] ?? ''));
    if ($q !== '') {
        $like    = '%' . $q . '%';
        $where[] = "(CONCAT(COALESCE(p.first_name,''), ' ', COALESCE(p.father_name,''), ' ', COALESCE(p.last_name,'')) LIKE ?
                  OR p.patient_number LIKE ? OR COALESCE(p.phone,'') LIKE ? OR COALESCE(p.mobile,'') LIKE ?)";
        array_push($args, $like, $like, $like, $like);
    }

    // حالة ملف المريض من القيم المسموحة فقط
    try {
        $status = api_status_filter($query, 'status', ['ACTIVE', 'INACTIVE', 'BLOCKED']);
    } catch (InvalidArgumentException $e) {
        return [400, ApiResponse::error(400, $e->getMessage(), ['status' => 'ACTIVE, INACTIVE, BLOCKED'])];
    }
    if ($status !== '') {
        $where[] = 'p.status = ?';
        $args[]  = $status;
    }

    $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM patients p {$whereSql}");
    $countStmt->execute($args);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT p.id, p.patient_number, p.first_name, p.father_name, p.last_name,
               p.gender, p.date_of_birth, p.phone, p.mobile, p.email, p.city,
               p.status, p.created_at
        FROM patients p
        {$whereSql}
        ORDER BY p.id DESC
        LIMIT " . (int)$perPage . " OFFSET " . (int)$offset . "
    ");
    $stmt->execute($args);

    return [200, ApiResponse::success($stmt->fetchAll(PDO::FETCH_ASSOC), 'قائمة المرضى', [
        'pagination' => [
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => (int)ceil($total / max($perPage, 1)),
        ],
    ])];
}

function api_patients_show($pdo, array $routeParams, array $query, array $ctx): array
{
    $row = api_patient_fetch_full($pdo, (int)$routeParams['id']);
    if ($row === null) {
        return [404, ApiResponse::error(404, 'المريض غير موجود')];
    }
    return [200, ApiResponse::success($row)];
}

/** جلب صف مريض كامل أو null */
function api_patient_fetch_full($pdo, int $id): ?array
{
    $stmt = $pdo->prepare("
        SELECT id, patient_number, first_name, father_name, last_name,
               gender, date_of_birth, blood_type, national_id,
               phone, mobile, email, address, city,
               status, insurance_provider, insurance_number,
               medical_history, allergies, current_medications,
               created_by, created_at, updated_at
        FROM patients WHERE id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

// ============================================
// الكتابة: إنشاء وتحديث (POST/PUT عبر توكن Bearer فقط)
// ============================================

/** الحقول المسموحة مع قواعدها — أسماؤها مطابقة لأعمدة الجدول لذا تُستخدم بأمان في بناء SQL */
function api_patient_fields(): array
{
    return [
        'first_name'              => ['type' => 'text',  'max' => 50],
        'father_name'             => ['type' => 'text',  'max' => 50],
        'last_name'               => ['type' => 'text',  'max' => 50],
        'national_id'             => ['type' => 'text',  'max' => 50],
        'date_of_birth'           => ['type' => 'date'],
        'gender'                  => ['type' => 'enum',  'values' => ['MALE', 'FEMALE']],
        'blood_type'              => ['type' => 'enum',  'values' => ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-']],
        'phone'                   => ['type' => 'text',  'max' => 20],
        'mobile'                  => ['type' => 'text',  'max' => 20],
        'email'                   => ['type' => 'email', 'max' => 100],
        'address'                 => ['type' => 'textarea'],
        'city'                    => ['type' => 'text',  'max' => 100],
        'emergency_contact_name'  => ['type' => 'text',  'max' => 100],
        'emergency_contact_phone' => ['type' => 'text',  'max' => 20],
        'medical_history'         => ['type' => 'textarea'],
        'allergies'               => ['type' => 'textarea'],
        'current_medications'     => ['type' => 'textarea'],
        'occupation'              => ['type' => 'text',  'max' => 100],
        'marital_status'          => ['type' => 'enum',  'values' => ['SINGLE', 'MARRIED', 'DIVORCED', 'WIDOWED']],
        'insurance_provider'      => ['type' => 'text',  'max' => 50],
        'insurance_number'        => ['type' => 'int'],
        'telegram_chat_id'        => ['type' => 'text',  'max' => 50],
        'status'                  => ['type' => 'enum',  'values' => ['ACTIVE', 'INACTIVE', 'BLOCKED']],
    ];
}

/**
 * تحقق موحد من حمولة المريض.
 * @param array $requiredFields حقول إلزامية عند الإنشاء (تُهمل في التحديث الجزئي)
 * @return array [$errors، $clean] حيث clean يحوي فقط الحقول المرسلَة الصالحة
 */
function api_validate_patient(array $input, array $requiredFields = []): array
{
    $errors = [];
    $clean  = [];

    foreach (api_patient_fields() as $field => $rule) {
        if (!array_key_exists($field, $input)) {
            continue;
        }
        $raw = is_string($input[$field]) ? trim($input[$field]) : $input[$field];

        switch ($rule['type']) {
            case 'text':
            case 'textarea':
                if ($raw === '' || $raw === null) { $clean[$field] = null; break; }
                if (!is_scalar($raw)) { $errors[$field] = 'قيمة غير صالحة'; break; }
                $val = (string)$raw;
                if (!empty($rule['max']) && mb_strlen($val) > $rule['max']) {
                    $errors[$field] = "الحد الأقصى {$rule['max']} حرفاً";
                    break;
                }
                $clean[$field] = $val;
                break;

            case 'email':
                if ($raw === '' || $raw === null) { $clean[$field] = null; break; }
                if (!is_string($raw) || !filter_var($raw, FILTER_VALIDATE_EMAIL) || mb_strlen($raw) > $rule['max']) {
                    $errors[$field] = 'بريد إلكتروني غير صالح';
                    break;
                }
                $clean[$field] = $raw;
                break;

            case 'date':
                if ($raw === '' || $raw === null) { $clean[$field] = null; break; }
                if (!is_string($raw) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                    $errors[$field] = 'التاريخ يجب أن يكون بصيغة YYYY-MM-DD';
                    break;
                }
                $clean[$field] = $raw;
                break;

            case 'int':
                if ($raw === '' || $raw === null) { $clean[$field] = null; break; }
                if (!ctype_digit((string)$raw)) { $errors[$field] = 'رقم غير صالح'; break; }
                $clean[$field] = (int)$raw;
                break;

            case 'enum':
                if ($raw === '' || $raw === null) { $clean[$field] = null; break; }
                if (!in_array($raw, $rule['values'], true)) {
                    $errors[$field] = 'القيم المسموحة: ' . implode(', ', $rule['values']);
                    break;
                }
                $clean[$field] = $raw;
                break;
        }
    }

    // الإلزامية تُفحص بعد التطبيع حتى يُحسب الفراغ "" كناقص
    foreach ($requiredFields as $required) {
        $val = $clean[$required] ?? null;
        if ($val === null || $val === '') {
            $errors[$required] = 'مطلوب';
        }
    }

    return [$errors, $clean];
}

/** POST patients — إنشاء مريض جديد برقم ملف مولّد بنفس آلية الواجهة */
function api_patients_create($pdo, array $routeParams, array $input, array $ctx): array
{
    [$errors, $clean] = api_validate_patient($input, ['first_name', 'last_name', 'phone']);
    if ($errors !== []) {
        return [400, ApiResponse::error(400, 'بيانات غير صحيحة', $errors)];
    }

    // تفرد الهوية الوطنية كما في صفحة المرضى
    if (!empty($clean['national_id'])) {
        $dup = $pdo->prepare("SELECT id FROM patients WHERE national_id = ?");
        $dup->execute([$clean['national_id']]);
        if ($dup->fetch() !== false) {
            return [409, ApiResponse::error(409, 'تعارض في البيانات', ['national_id' => 'رقم الهوية موجود مسبقاً'])];
        }
    }

    $data = $clean;
    $data += ['status' => 'ACTIVE'];
    $data['patient_number'] = generatePatientNumber($pdo);
    $data['created_by']     = isset($ctx['user_id']) && $ctx['user_id'] !== null ? (int)$ctx['user_id'] : null;

    $columns = implode(', ', array_keys($data));
    $marks   = implode(', ', array_map(static fn ($k) => ':' . $k, array_keys($data)));

    $stmt = $pdo->prepare("INSERT INTO patients ({$columns}, created_at) VALUES ({$marks}, NOW())");
    foreach ($data as $k => $v) {
        $stmt->bindValue(':' . $k, $v, $v === null ? PDO::PARAM_NULL : (is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR));
    }
    $stmt->execute();

    return [201, ApiResponse::success(api_patient_fetch_full($pdo, (int)$pdo->lastInsertId()), 'تم إنشاء المريض')];
}

/** PUT patients/{id} — تحديث جزئي للحقول المرسلة فقط */
function api_patients_update($pdo, array $routeParams, array $input, array $ctx): array
{
    $id = (int)$routeParams['id'];

    $exists = $pdo->prepare("SELECT id FROM patients WHERE id = ?");
    $exists->execute([$id]);
    if ($exists->fetch() === false) {
        return [404, ApiResponse::error(404, 'المريض غير موجود')];
    }

    [$errors, $clean] = api_validate_patient($input);
    if ($errors !== []) {
        return [400, ApiResponse::error(400, 'بيانات غير صحيحة', $errors)];
    }
    if ($clean === []) {
        return [400, ApiResponse::error(400, 'لا توجد حقول صالحة للتحديث')];
    }

    if (!empty($clean['national_id'])) {
        $dup = $pdo->prepare("SELECT id FROM patients WHERE national_id = ? AND id <> ?");
        $dup->execute([$clean['national_id'], $id]);
        if ($dup->fetch() !== false) {
            return [409, ApiResponse::error(409, 'تعارض في البيانات', ['national_id' => 'رقم الهوية مسجل لمريض آخر'])];
        }
    }

    $clean['updated_by'] = isset($ctx['user_id']) && $ctx['user_id'] !== null ? (int)$ctx['user_id'] : null;

    $setParts = [];
    foreach (array_keys($clean) as $col) {
        $setParts[] = "{$col} = :{$col}";
    }
    $setSql = implode(', ', $setParts);

    $stmt = $pdo->prepare("UPDATE patients SET {$setSql} WHERE id = :__id");
    foreach ($clean as $col => $val) {
        $stmt->bindValue(':' . $col, $val, $val === null ? PDO::PARAM_NULL : (is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR));
    }
    $stmt->bindValue(':__id', $id, PDO::PARAM_INT);
    $stmt->execute();

    return [200, ApiResponse::success(api_patient_fetch_full($pdo, $id), 'تم تحديث بيانات المريض')];
}
