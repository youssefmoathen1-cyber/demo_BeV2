<?php
/**
 * صفحة إرسال رسالة جماعية لجميع المرضى المسجلين.
 * - رسالة نصية و/أو صور مرفقة (حتى 5 صور).
 * - مهلة مضبوطة بين كل مريض وآخر لتجنّب حظر واتساب.
 * - عند وجود Telegram Chat ID للمريض تُرسل الرسالة له أيضاً عبر تيليجرام (بلا دعوة الانضمام).
 * - التنفيذ عبر عامل CLI خلف الكواليس مع عرض تقدم مباشر.
 */
$pageTitle = 'الرسائل الجماعية للمرضى';
$activePage = 'ai_reminder';

require_once __DIR__ . '/../../config/env.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/whatsapp_notifier.php';

$bulkDir = dirname(__DIR__, 2) . '/logs/bulk';
$uploadDir = dirname(__DIR__, 2) . '/uploads/bulk';
if (!is_dir($bulkDir)) @mkdir($bulkDir, 0755, true);
if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);

function _findCliPhp() {
    if (PHP_BINARY !== '' && is_executable(PHP_BINARY)
        && stripos(PHP_BINARY, 'php-fpm') === false
        && stripos(basename(PHP_BINARY), 'php') === 0) {
        return PHP_BINARY;
    }
    foreach (['/www/server/php/84/bin/php', '/www/server/php/83/bin/php', '/www/server/php/82/bin/php',
              '/www/server/php/81/bin/php', '/www/server/php/80/bin/php',
              '/usr/bin/php', '/usr/local/bin/php', 'php'] as $p) {
        if (is_executable($p)) return $p;
    }
    return 'php';
}

function _spawnWorker($jobId) {
    $php = _findCliPhp();
    $worker = __DIR__ . '/bulk_send_worker.php';
    if (stripos(PHP_OS, 'WIN') === 0) {
        $cmd = 'start /B "" "' . $php . '" "' . $worker . '" ' . $jobId . ' > NUL 2>&1';
    } else {
        $cmd = 'nohup "' . $php . '" "' . $worker . '" ' . $jobId . ' > /dev/null 2>&1 &';
    }
    $p = @popen($cmd, 'r');
    if ($p) pclose($p);
    return true;
}

$action = $_GET['action'] ?? '';

// ---------- حالة سير الوظيفة (JSON) ----------
if ($action === 'status') {
    $job = $_GET['job'] ?? '';
    if (!preg_match('/^[A-Za-z0-9_]{8,60}$/', (string)$job)) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['state' => 'bad_job']);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    $sf = $bulkDir . '/' . $job . '.status.json';
    if (!is_file($sf)) {
        echo json_encode(['state' => 'missing']);
        exit;
    }
    echo file_get_contents($sf);
    exit;
}

// ---------- إلغاء وظيفة ----------
if ($action === 'cancel') {
    $job = $_GET['job'] ?? '';
    if (preg_match('/^[A-Za-z0-9_]{8,60}$/', (string)$job)) {
        @file_put_contents($bulkDir . '/' . $job . '.cancel', '1');
    }
    header('Location: bulk_send.php');
    exit;
}

// ---------- حذف وظيفة نهائيًا ----------
if ($action === 'delete') {
    $job = $_GET['job'] ?? '';
    if (preg_match('/^[A-Za-z0-9_]{8,60}$/', (string)$job)) {
        foreach ([$job . '.json', $job . '.status.json', $job . '.cancel'] as $fn) {
            $p = $bulkDir . '/' . $fn;
            if (is_file($p)) @unlink($p);
        }
    }
    header('Location: bulk_send.php');
    exit;
}

// ---------- إفراغ كل بيانات الإرسال الجماعي ----------
if ($action === 'wipe') {
    foreach (glob($bulkDir . '/*.json') ?: [] as $f) @unlink($f);
    foreach (glob($bulkDir . '/*.status.json') ?: [] as $f) @unlink($f);
    foreach (glob($bulkDir . '/*.cancel') ?: [] as $f) @unlink($f);
    if (is_dir($uploadDir)) {
        foreach (glob($uploadDir . '/*') ?: [] as $f) {
            if (is_file($f)) @unlink($f);
        }
    }
    $pdo->exec("DELETE FROM whatsapp_queue WHERE notification_type = 'BULK'");
    header('Location: bulk_send.php?wiped=1');
    exit;
}

// ---------- بحث المرضى (إكمال ترقائي لتحديد مستلمين محددين) ----------
if ($action === 'search_patients') {
    header('Content-Type: application/json; charset=utf-8');
    $term = trim((string)($_GET['term'] ?? ''));
    if (mb_strlen($term) < 2) {
        echo json_encode([]);
        exit;
    }
    $nameSearch = buildWordSearchConditions($term, ['first_name', 'father_name', 'last_name']);
    $sql = "SELECT p.id, p.first_name, p.father_name, p.last_name, p.patient_number,
                   COALESCE(NULLIF(TRIM(p.phone), ''), NULLIF(TRIM(p.mobile), '')) AS raw_phone,
                   p.telegram_chat_id
            FROM patients p
            WHERE p.status = 'ACTIVE' AND p.is_active = 1 AND p.deleted_at IS NULL
              AND ({$nameSearch['conditions']} OR p.patient_number LIKE :search)
            ORDER BY p.first_name, p.last_name
            LIMIT 20";
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':search', '%' . $term . '%', PDO::PARAM_STR);
    foreach ($nameSearch['params'] as $k => $v) $stmt->bindValue($k, $v, PDO::PARAM_STR);
    try {
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $fullName = trim((string)$row['first_name'] . ' ' . ($row['father_name'] ?? '') . ' ' . (string)$row['last_name']);
            $out[] = [
                'id'               => (int)$row['id'],
                'label'            => $fullName . ' - ' . $row['patient_number'],
                'name'             => $fullName,
                'patient_number'   => (string)$row['patient_number'],
                'phone'            => trim((string)($row['raw_phone'] ?? '')),
                'telegram_chat_id' => trim((string)($row['telegram_chat_id'] ?? '')),
            ];
        }
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        error_log('bulk search_patients: ' . $e->getMessage());
        echo json_encode(['error' => 'حدث خطأ أثناء البحث']);
    }
    exit;
}

// ---------- إنشاء وظيفة إرسال ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    $message = trim((string)($_POST['message'] ?? ''));
    $delay = max(3, min(120, (float)($_POST['delay'] ?? 8)));
    $errors = [];
    $images = [];

    if (!empty($_FILES['images']['name'][0])) {
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        $totalFiles = is_array($_FILES['images']['name']) ? count($_FILES['images']['name']) : 0;
        if ($totalFiles > 5) $totalFiles = 5;
        for ($i = 0; $i < $totalFiles; $i++) {
            if ($_FILES['images']['error'][$i] !== UPLOAD_ERR_OK) {
                $errors[] = "فشل رفع الصورة رقم " . ($i + 1);
                continue;
            }
            if ($_FILES['images']['size'][$i] > 8 * 1024 * 1024) {
                $errors[] = "الصورة رقم " . ($i + 1) . " أكبر من 8MB";
                continue;
            }
            $info = @getimagesize($_FILES['images']['tmp_name'][$i]);
            $mime = $info ? $info['mime'] : (@finfo_file(finfo_open(FILEINFO_MIME_TYPE), $_FILES['images']['tmp_name'][$i]) ?: '');
            if (!isset($extMap[$mime])) {
                $errors[] = "الصورة رقم " . ($i + 1) . " غير مدعومة (يُسمح jpg/png/webp/gif)";
                continue;
            }
            $images[] = $_FILES['images']['tmp_name'][$i] . '|' . $mime;
        }
    }

    if ($message === '' && empty($images)) {
        showMessage('error', 'أدخل نص الرسالة أو ارفع صورة واحدة على الأقل');
        header('Location: bulk_send.php');
        exit;
    }

    $selIds = isset($_POST['recipient_ids']) && is_array($_POST['recipient_ids'])
        ? array_values(array_filter(array_map('intval', (array)$_POST['recipient_ids'])))
        : [];
    $whereExtra = '';
    if (!empty($selIds)) {
        $whereExtra = ' AND p.id IN (' . implode(',', $selIds) . ')';
    }
    $phoneCond = empty($selIds)
        ? " AND (TRIM(COALESCE(p.phone, '')) <> '' OR TRIM(COALESCE(p.mobile, '')) <> '')"
        : '';
    $recStmt = $pdo->query("
        SELECT p.id AS patient_id,
               TRIM(CONCAT_WS(' ', p.first_name, p.father_name, p.last_name)) AS name,
               COALESCE(NULLIF(TRIM(p.phone), ''), NULLIF(TRIM(p.mobile), '')) AS raw_phone,
               p.telegram_chat_id
        FROM patients p
        WHERE p.status = 'ACTIVE' AND p.is_active = 1 AND p.deleted_at IS NULL
          $phoneCond
          $whereExtra
        ORDER BY p.id
    ");
    $recipients = [];
    $skippedNames = [];
    foreach ($recStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $raw = trim((string)($row['raw_phone'] ?? ''));
        if ($raw === '') {
            $skippedNames[] = trim((string)$row['name']) . ' (بدون رقم)';
            continue;
        }
        $norm = waNormalizePhone($raw);
        if (!waValidPhone($norm)) {
            $skippedNames[] = trim((string)$row['name']) . ' (' . $raw . ')';
            continue;
        }
        $recipients[] = [
            'patient_id'      => (int)$row['patient_id'],
            'name'            => (string)$row['name'],
            'phone'           => $norm,
            'telegram_chat_id' => trim((string)($row['telegram_chat_id'] ?? '')),
        ];
    }
    if (!empty($selIds) && !empty($skippedNames)) {
        if (count($skippedNames) <= 6) {
            $errors[] = "لم تُضف بعض الأسماء المحددة (أُضيف " . count($recipients) . " من أصل " . count($selIds) . "): " . implode(' — ', $skippedNames);
        } else {
            $errors[] = "لم تُضف " . count($skippedNames) . " اسمًا من " . count($selIds) . " (أُضيف " . count($recipients) . ") لأنها لا تملك رقم واتساب صالحًا.";
        }
    }
    if (!empty($selIds) && count($recipients) < count($selIds) && empty($skippedNames)) {
        $errors[] = "بعض الأسماء المحددة غير موجودة أو غير نشطة (أُضيف " . count($recipients) . " من أصل " . count($selIds) . ").";
    }

    if (empty($recipients)) {
        $reason = 'لا يوجد مرضى بأرقام واتساب صالحة للإرسال';
        if (!empty($skippedNames)) {
            $reason .= (count($skippedNames) > 6)
                ? ' (رُفض ' . count($skippedNames) . ' اسمًا).'
                : ': ' . implode(' — ', $skippedNames);
        }
        showMessage('error', $reason);
        header('Location: bulk_send.php');
        exit;
    }

    $jobId = 'b_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));

    // حفظ الصور
    $savedImages = [];
    foreach ($images as $k => $entry) {
        list($tmp, $mime) = explode('|', $entry, 2);
        $ext = isset($extMap[$mime]) ? $extMap[$mime] : 'jpg';
        $dest = $uploadDir . '/' . $jobId . '_img' . $k . '.' . $ext;
        if (@move_uploaded_file($tmp, $dest)) {
            $savedImages[] = $dest;
        } else {
            $errors[] = "تعذر حفظ الصورة رقم " . ($k + 1);
        }
    }

    $jobPayload = [
        'message'     => $message,
        'delay'       => $delay,
        'images'      => $savedImages,
        'created_by'  => (int)($_SESSION['user_id'] ?? 0),
        'recipients'  => $recipients,
    ];
    file_put_contents($bulkDir . '/' . $jobId . '.json', json_encode($jobPayload, JSON_UNESCAPED_UNICODE));

    if (!empty($errors)) {
        foreach ($errors as $er) showMessage('warning', $er);
    }

    _spawnWorker($jobId);
    header('Location: bulk_send.php?job=' . $jobId);
    exit;
}

// ---------- قائمة الوظائف ----------
function _listJobs($dir) {
    $jobs = [];
    if (!is_dir($dir)) return $jobs;
    foreach (glob($dir . '/*.json') as $f) {
        $base = basename($f, '.json');
        if (strpos($base, '.status') !== false || strpos($base, '.cancel') !== false) continue;
        $statFile = $dir . '/' . $base . '.status.json';
        $st = is_file($statFile) ? json_decode((string)file_get_contents($statFile), true) : null;
        $meta = json_decode((string)file_get_contents($f), true);
        $jobs[] = [
            'id'      => $base,
            'created' => filemtime($f),
            'message' => mb_substr((string)($meta['message'] ?? ''), 0, 90),
            'images'  => count($meta['images'] ?? []),
            'total'   => count($meta['recipients'] ?? []),
            'st'      => $st,
        ];
    }
    usort($jobs, fn($a, $b) => $b['created'] <=> $a['created']);
    return $jobs;
}

$jobs = _listJobs($bulkDir);

// ---------- عرض صفحة وظيفة جارية ----------
$viewJob = isset($_GET['job']) && preg_match('/^[A-Za-z0-9_]{8,60}$/', (string)$_GET['job']) ? (string)$_GET['job'] : '';
if ($viewJob !== '' && !is_file($bulkDir . '/' . $viewJob . '.json')) $viewJob = '';

$waCfg = waGetSettings($pdo);
$gateway = [];
if ($waCfg['driver'] === 'BAILEYS' && $waCfg['gateway_token'] !== '') {
    $gateway = waGatewayStatus($waCfg['gateway_url'] ?: 'http://127.0.0.1:3456', $waCfg['gateway_token']);
}
$patientTotals = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(TRIM(COALESCE(p.phone, '')) <> '' OR TRIM(COALESCE(p.mobile, '')) <> '') AS with_phone
    FROM patients p
    WHERE p.status = 'ACTIVE' AND p.is_active = 1 AND p.deleted_at IS NULL
")->fetch();

include __DIR__ . '/../../includes/header.php';
?>

<style>
.bulk-card { border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,.06); }
.bulk-progress { height: 22px; border-radius: 12px; }
.telegram-badge { background:#29b6f6; color:#fff; }
.wa-badge { background:#25d366; color:#fff; }
</style>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h3 class="mb-0"><i class="bi bi-send-fill me-2"></i>الرسائل الجماعية للمرضى</h3>
    <div class="d-flex gap-2">
        <span class="badge wa-badge fs-6 px-3 py-2"><i class="bi bi-whatsapp me-1"></i>واتساب</span>
        <span class="badge telegram-badge fs-6 px-3 py-2"><i class="bi bi-telegram me-1"></i>تليجرام</span>
    </div>
</div>

<?php if ($viewJob === ''): ?>

<?php if (isset($_GET['wiped'])): ?>
<div class="alert alert-success">تم إفراغ جميع بيانات الإرسال الجماعي.</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="card bulk-card border-0">
            <div class="card-body">
                <h5 class="card-title"><i class="bi bi-info-circle me-1"></i>حالة الإرسال</h5>
                <ul class="list-group list-group-flush small">
                    <li class="list-group-item d-flex justify-content-between px-0">
                        <span>الناقل الحالي</span>
                        <strong><?php echo htmlspecialchars(waDriverLabel($waCfg['driver'])); ?></strong>
                    </li>
                    <?php if ($waCfg['driver'] === 'BAILEYS'): ?>
                    <li class="list-group-item d-flex justify-content-between px-0">
                        <span>حالة البوابة</span>
                        <strong class="<?php echo !empty($gateway['connected']) ? 'text-success' : 'text-danger'; ?>">
                            <?php echo !empty($gateway['connected']) ? 'متصلة' : 'غير متصلة'; ?>
                        </strong>
                    </li>
                    <li class="list-group-item d-flex justify-content-between px-0">
                        <span>الرقم المتصل</span>
                        <strong dir="ltr"><?php echo htmlspecialchars((string)($gateway['phone'] ?? $waCfg['number'] ?? '—')); ?></strong>
                    </li>
                    <?php endif; ?>
                    <li class="list-group-item d-flex justify-content-between px-0">
                        <span>مرضى نشطون</span>
                        <strong><?php echo (int)$patientTotals['total']; ?></strong>
                    </li>
                    <li class="list-group-item d-flex justify-content-between px-0">
                        <span>لديهم رقم هاتف</span>
                        <strong><?php echo (int)$patientTotals['with_phone']; ?></strong>
                    </li>
                </ul>
                <div class="alert alert-warning small mt-3 mb-0">
                    ⚠️ لتجنّب حظر الواتساب يُطبَّق تأخير بين كل مريض والمريض التالي. المدة المسموحة الدنيا: <strong>3 ثوانٍ</strong>، والموصى بها: <strong>8-15 ثانية</strong>.
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card bulk-card border-0">
            <div class="card-body">
                <h5 class="card-title mb-3"><i class="bi bi-pencil-square me-1"></i>إنشاء رسالة جماعية جديدة</h5>
                <form method="POST" enctype="multipart/form-data" action="bulk_send.php" class="row g-3">
                    <input type="hidden" name="action" value="create">
                    <div class="col-12">
                        <label class="form-label">نص الرسالة</label>
                        <textarea name="message" rows="5" class="form-control" placeholder="اكتب الرسالة هنا... يمكنك استخدام {name} للاسم الشخصي و {phone} للرقم."></textarea>
                        <div class="form-text">عند عدم وجود قناة تيليجرام للمريض تُضاف دعوة الانضمام للبوت @<?= htmlspecialchars(getSystemSetting('bot_telegram_bot_username', null, 'ClinicFbot')) ?> تلقائيًا لنص واتساب. وجود Chat ID يُرسل الرسالة نفسها عبر تليجرام دون دعوة.</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label">صور مرفقة (اختياري — حتى 5 صور)</label>
                        <input type="file" name="images[]" class="form-control" accept=".jpg,.jpeg,.png,.webp,.gif" multiple>
                        <div class="form-text">صور إعلانية/توعوية تُرسل للمريض مع نص الرسالة (الواتساب والتليجرام).</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label">مستلمون محددون (اختياري)</label>
                        <div class="position-relative">
                            <input type="text" id="bulkPatientSearch" class="form-control form-control-sm rounded-pill"
                                   placeholder="ابحث عن مريض بالاسم أو الرقم (أدخل حرفين على الأقل)..." autocomplete="off">
                            <div id="bulkPatientResults" class="header-search-results"></div>
                        </div>
                        <div id="bulkSelectedList" class="d-flex flex-wrap gap-2 mt-2"></div>
                        <div class="form-text">اختر أسماء محددة تُرسل إليها الرسالة فقط. عند ترك الحقل فارغًا يُرسل لكل المرضى النشطين.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">المهلة بين كل مريض وآخر (ثانية)</label>
                        <input type="number" name="delay" class="form-control" value="8" min="3" max="120" step="1" dir="ltr">
                    </div>
                    <div class="col-12 d-flex gap-2">
                        <button type="submit" class="btn btn-primary px-4"><i class="bi bi-send me-1"></i>بدء الإرسال</button>
                        <button type="reset" class="btn btn-outline-secondary">تفريغ</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var $input = document.getElementById('bulkPatientSearch');
    if (!$input) return;
    var $box = document.getElementById('bulkPatientResults');
    var $list = document.getElementById('bulkSelectedList');
    var $jInput = $('#bulkPatientSearch');
    var $jBox = $('#bulkPatientResults');
    var $jList = $('#bulkSelectedList');
    var timer = null;
    var selected = {};
    function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }
    function renderSelected() {
        $jList.empty();
        Object.keys(selected).forEach(function (id) {
            var s = selected[id];
            var chip = $('<span class="badge fs-6" style="background:#e7f1ff;color:#0a58ca;border:1px solid #b6d4fe;padding:6px 10px;font-weight:400;"></span>');
            chip.text(s.name);
            if ((s.phone || '').length >= 9) chip.append(document.createTextNode(' — ' + s.phone));
            var x = $('<a href="#" style="margin-inline-start:6px;color:#d33;font-weight:700;text-decoration:none;">×</a>');
            x.on('click', function (e) {
                e.preventDefault();
                delete selected[id];
                renderSelected();
            });
            chip.append(x);
            $('<input type="hidden" name="recipient_ids[]" value="' + id + '">').appendTo(chip);
            $jList.append(chip);
        });
    }
    $jInput.on('input', function () {
        var q = $.trim($jInput.val());
        clearTimeout(timer);
        if (q.length < 2) { $jBox.hide().empty(); return; }
        timer = setTimeout(function () {
            fetch(BASE_URL + '/pages/ai_reminder/bulk_send.php?action=search_patients&term=' + encodeURIComponent(q), {
                headers: { 'X-CSRF-Token': window.csrfToken || '' }
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                $jBox.empty();
                if (!Array.isArray(data) || !data.length || data.error) { $jBox.hide(); return; }
                data.forEach(function (p) {
                    var $a = $('<a class="header-search-item" href="#"></a>');
                    $a.append('<div class="hsi-name">' + esc(p.name) + (selected[p.id] ? ' <span style="color:#0a58ca">✓</span>' : '') + '</div>');
                    $a.append('<div class="hsi-num"><i class="fas fa-id-card me-1"></i>' + esc(p.patient_number) + (p.phone ? '  ☎ ' + esc(p.phone) : '') + '</div>');
                    $a.on('click', function (e) {
                        e.preventDefault();
                        selected[p.id] = { id: p.id, name: p.name, phone: p.phone };
                        renderSelected();
                        $jInput.val('').focus();
                        $jBox.hide().empty();
                    });
                    $jBox.append($a);
                });
                $jBox.show();
            })
            .catch(function () { $jBox.hide().empty(); });
        }, 250);
    });
    $(document).on('click', function (e) {
        if ($(e.target).closest('#bulkPatientSearch, #bulkPatientResults').length === 0) $jBox.hide().empty();
    });
    $jInput.on('keydown', function (e) {
        if (e.key === 'Escape') { $jBox.hide().empty(); $jInput.blur(); }
    });
})();
</script>

<?php if (!empty($jobs)): ?>
<div class="card bulk-card border-0 mt-4">
    <div class="card-body">
        <h5 class="card-title"><i class="bi bi-clock-history me-1"></i>وظائف الإرسال السابقة</h5>
        <div class="table-responsive">
            <table class="table table-hover align-middle small">
                <thead>
                    <tr>
                        <th>المعرف</th>
                        <th>الرسالة</th>
                        <th>صور</th>
                        <th>المستلمون</th>
                        <th>المُرسل</th>
                        <th>الحالة</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($jobs as $j): $st = $j['st']; ?>
                    <tr>
                        <td dir="ltr"><?php echo htmlspecialchars($j['id']); ?></td>
                        <td style="max-width:260px"><?php echo htmlspecialchars($j['message']); ?></td>
                        <td><?php echo $j['images']; ?></td>
                        <td><?php echo $j['total']; ?></td>
                        <td><?php echo $st ? ($st['ok'] . '/' . $st['total']) : '—'; ?></td>
                        <td>
                            <?php if ($st && !empty($st['finished']) && empty($st['stopped'])): ?>
                                <span class="badge bg-success">مكتملة</span>
                            <?php elseif ($st && !empty($st['stopped'])): ?>
                                <span class="badge bg-secondary">متوقفة</span>
                            <?php elseif ($st): ?>
                                <span class="badge bg-primary">جارٍ…</span>
                            <?php else: ?>
                                <span class="badge bg-secondary">لم تبدأ</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end">
                            <a href="bulk_send.php?job=<?php echo urlencode($j['id']); ?>" class="btn btn-sm btn-outline-primary">فتح</a>
                            <?php if (!$st || (empty($st['finished']) && empty($st['stopped']))): ?>
                                <a href="bulk_send.php?action=cancel&job=<?php echo urlencode($j['id']); ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('إيقاف هذه الوظيفة؟')">إيقاف</a>
                            <?php endif; ?>
                            <a href="bulk_send.php?action=delete&job=<?php echo urlencode($j['id']); ?>" class="btn btn-sm btn-outline-secondary" onclick="return confirm('حذف هذه الوظيفة نهائيًا؟')">حذف</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card border-danger bulk-card mt-4">
    <div class="card-body">
        <h5 class="card-title text-danger"><i class="bi bi-exclamation-triangle me-1"></i>إفراغ كل البيانات</h5>
        <p class="small text-muted mb-2">
            حذف نهائي لكل بيانات الإرسال الجماعي: ملفات الوظائف، الصور المرفوعة، وسجلات
            <code>whatsapp_queue</code> من نوع <code>BULK</code>. لا تُمسّ تنبيهات المواعيد.
            كما تُحذف البيانات الأقدم من 90 يومًا تلقائيًا عبر كرون يومي.
        </p>
        <a href="bulk_send.php?action=wipe"
           class="btn btn-outline-danger"
           onclick="return confirm('سيتم حذف جميع الوظائف والملفات والصور وسجلات الإرسال الجماعي نهائيًا. هل أنت متأكد؟')">
            <i class="bi bi-trash3 me-1"></i>إفراغ كل البيانات الآن
        </a>
    </div>
</div>

<?php else: ?>

<?php
$jobMeta = json_decode((string)file_get_contents($bulkDir . '/' . $viewJob . '.json'), true);
$jobStatFile = $bulkDir . '/' . $viewJob . '.status.json';
$jobStat = is_file($jobStatFile) ? json_decode((string)file_get_contents($jobStatFile), true) : null;
?>

<div class="card bulk-card border-0">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <h5 class="mb-0"><i class="bi bi-send me-1"></i>تقدم الإرسال</h5>
            <div>
                <a href="bulk_send.php" class="btn btn-sm btn-outline-secondary">العودة</a>
                <a href="bulk_send.php?job=<?php echo urlencode($viewJob); ?>&view=recipients" class="btn btn-sm btn-outline-info">المستلمون (<?php echo (int)count($jobMeta['recipients'] ?? []); ?>)</a>
                <a href="bulk_send.php?action=cancel&job=<?php echo urlencode($viewJob); ?>" class="btn btn-sm btn-outline-danger" id="btnStop" <?php echo ($jobStat && !empty($jobStat['finished'])) ? 'style="display:none"' : ''; ?>>إيقاف</a>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <div class="border rounded p-3">
                    <div class="text-muted small">المستلمون الكلي</div>
                    <div class="fs-4 fw-bold" id="stTotal"><?php echo (int)count($jobMeta['recipients'] ?? []); ?></div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="border rounded p-3">
                    <div class="text-muted small">المرسَل بنجاح</div>
                    <div class="fs-4 fw-bold text-success" id="stOk"><?php echo $jobStat ? (int)$jobStat['ok'] : 0; ?></div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="border rounded p-3">
                    <div class="text-muted small">فشل</div>
                    <div class="fs-4 fw-bold text-danger" id="stFail"><?php echo $jobStat ? (int)$jobStat['fail'] : 0; ?></div>
                </div>
            </div>
        </div>

        <div class="progress bulk-progress mb-2">
            <div class="progress-bar progress-bar-striped progress-bar-animated" id="bar"
                 style="width:<?php echo $jobStat ? round(($jobStat['done'] / max(1, $jobStat['total'])) * 100) : 0; ?>%"></div>
        </div>
        <div class="d-flex justify-content-between small mb-3">
            <span id="stDone"><?php echo $jobStat ? (int)$jobStat['done'] : 0; ?> / <?php echo (int)count($jobMeta['recipients'] ?? []); ?></span>
            <span id="stCurrent"><?php echo $jobStat ? htmlspecialchars((string)($jobStat['current'] ?? '')) : ''; ?></span>
        </div>

        <div id="stState" class="mb-2"></div>

        <?php if (!empty($jobMeta['message'])): ?>
        <div class="alert alert-light border small mb-2">
            <strong>نص الرسالة:</strong><br><?php echo nl2br(htmlspecialchars((string)$jobMeta['message'])); ?>
        </div>
        <?php endif; ?>
        <?php if (!empty($jobMeta['images'])): ?>
        <div class="alert alert-light border small mb-2">
            <strong>صور مرفقة:</strong> <?php echo count($jobMeta['images']); ?> صورة
            <div class="d-flex flex-wrap gap-2 mt-2">
                <?php foreach ($jobMeta['images'] as $img): ?>
                <img src="/uploads/bulk/<?php echo basename($img); ?>" alt="img" style="width:70px;height:70px;object-fit:cover;border-radius:8px">
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
        <div class="alert alert-info small mb-0">
            ⚠️ لا تغلق هذه الصفحة، يكتمل الإرسال بالخلفية. المهلة بين المرضى: <strong><?php echo (int)$jobMeta['delay']; ?> ثانية</strong>.
        </div>
    </div>
</div>

<?php
// ---------- عرض المستلمين ----------
$viewRecipients = ($_GET['view'] ?? '') === 'recipients';
if ($viewRecipients):
    $recs = $jobMeta['recipients'] ?? [];
    $totalRec = count($recs);
    $perPage = 100;
    $pages = max(1, (int)ceil($totalRec / $perPage));
    $page = max(1, min((int)($_GET['page'] ?? 1), $pages));
    $slice = array_slice($recs, ($page - 1) * $perPage, $perPage);
    $qStat = [];
    $phones = array_values(array_filter(array_map(fn($r) => (string)ltrim((string)($r['phone'] ?? ''), '+'), $slice)));
    if ($phones) {
        $phIn = implode(',', array_fill(0, count($phones), '?'));
        $st = $pdo->prepare("SELECT recipient_phone, status, sent_at FROM whatsapp_queue WHERE REPLACE(recipient_phone, '+', '') IN ($phIn)");
        $st->execute($phones);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $qStat[ltrim($row['recipient_phone'], '+')] = $row;
    }
?>
<div class="card bulk-card border-0 mt-3">
    <div class="card-body">
        <h5 class="card-title"><i class="bi bi-people me-1"></i>المستلمون <span class="text-muted small">(<?php echo $totalRec; ?>)</span></h5>
        <div class="table-responsive">
            <table class="table table-hover align-middle small">
                <thead>
                    <tr><th>#</th><th>الاسم</th><th>الهاتف</th><th>تيليجرام</th><th>حالة الإرسال</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($slice as $i => $r):
                        $phN = (string)ltrim((string)($r['phone'] ?? ''), '+');
                        $qs = $qStat[$phN] ?? null;
                    ?>
                    <tr>
                        <td><?php echo ($page - 1) * $perPage + $i + 1; ?></td>
                        <td><?php echo htmlspecialchars((string)($r['name'] ?? '')); ?></td>
                        <td dir="ltr"><?php echo htmlspecialchars((string)$phN); ?></td>
                        <td dir="ltr"><?php echo htmlspecialchars((string)($r['telegram_chat_id'] ?? '')); ?></td>
                        <td>
                            <?php if ($qs): ?>
                                <?php if ($qs['status'] === 'SENT'): ?><span class="badge bg-success">تم الإرسال</span>
                                <?php elseif ($qs['status'] === 'FAILED'): ?><span class="badge bg-danger">فشل</span>
                                <?php else: ?><span class="badge bg-warning text-dark">معلّق</span><?php endif; ?>
                            <?php else: ?><span class="badge bg-secondary">لم يُرسل</span><?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
        <nav>
            <ul class="pagination pagination-sm">
                <?php for ($p = 1; $p <= $pages; $p++): ?>
                <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
                    <a class="page-link" href="bulk_send.php?job=<?php echo urlencode($viewJob); ?>&view=recipients&page=<?php echo $p; ?>"><?php echo $p; ?></a>
                </li>
                <?php endfor; ?>
            </ul>
        </nav>
        <?php endif; ?>
    </div>
</div>

<?php
        $failedPhones = [];
        $reasonByPhone = [];
        if ($jobStat && !empty($jobStat['errors'])) {
            foreach ($jobStat['errors'] as $e) {
                $ph = (string)ltrim((string)($e['phone'] ?? ''), '+');
                if ($ph === '') continue;
                $failedPhones[$ph] = true;
                if (!isset($reasonByPhone[$ph])) $reasonByPhone[$ph] = 'فشل إرسال التيليجرام';
            }
        }
        $fqStmt = $pdo->query("SELECT recipient_phone, error_message FROM whatsapp_queue WHERE notification_type = 'BULK' AND status = 'FAILED'");
        foreach ($fqStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ph = (string)ltrim((string)$row['recipient_phone'], '+');
            if ($ph === '') continue;
            $failedPhones[$ph] = true;
            $reasonByPhone[$ph] = trim((string)($row['error_message'] ?? '')) !== '' ? (string)$row['error_message'] : 'فشل إرسال الواتساب';
        }
        $failedRecs = [];
        foreach ($recs as $r) {
            $ph = (string)ltrim((string)($r['phone'] ?? ''), '+');
            if (isset($failedPhones[$ph])) {
                $failedRecs[] = ['name' => (string)($r['name'] ?? ''), 'phone' => $ph, 'reason' => $reasonByPhone[$ph] ?? 'فشل الإرسال'];
            }
        }
        ?>
        <?php if (!empty($failedRecs)): ?>
        <div class="card bulk-card border-danger mt-3">
            <div class="card-body">
                <h5 class="card-title text-danger"><i class="bi bi-x-circle me-1"></i>أسماء فشل إرسالها <span class="text-muted small">(<?php echo count($failedRecs); ?>)</span></h5>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small">
                        <thead>
                            <tr><th>#</th><th>الاسم</th><th>الهاتف</th><th>سبب الفشل</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($failedRecs as $fi => $fr): ?>
                            <tr>
                                <td><?php echo $fi + 1; ?></td>
                                <td><?php echo htmlspecialchars($fr['name']); ?></td>
                                <td dir="ltr"><?php echo htmlspecialchars($fr['phone']); ?></td>
                                <td class="text-danger small"><?php echo htmlspecialchars($fr['reason']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
<?php endif; ?>

<?php $pollMs = max(2000, (int)($jobMeta['delay'] ?? 8) * 1000); ?>

<script>
const JOB = <?php echo json_encode($viewJob); ?>;
const TOTAL = <?php echo (int)count($jobMeta['recipients'] ?? []); ?>;
const POLL_MS = <?php echo (int)$pollMs; ?>;
let missingTries = 0;
function poll() {
    if (document.hidden) { setTimeout(poll, Math.max(POLL_MS, 5000)); return; }
    fetch('bulk_send.php?action=status&job=' + encodeURIComponent(JOB), {headers: {'Accept': 'application/json'}})
        .then(r => r.json())
        .then(s => {
            if (s.state === 'unauthorized') {
                document.getElementById('stState').innerHTML = '<span class="badge bg-warning text-dark">انتهت الجلسة — أعد تسجيل الدخول للمتابعة</span>';
                return;
            }
            if (s.state === 'missing' || !s.total) {
                missingTries++;
                if (missingTries <= 3) { setTimeout(poll, POLL_MS); return; }
                document.getElementById('stState').innerHTML = '<span class="badge bg-secondary">الوظيفة لم تعد موجودة</span>';
                return;
            }
            missingTries = 0;
            document.getElementById('stTotal').textContent = s.total;
            document.getElementById('stOk').textContent = s.ok;
            document.getElementById('stFail').textContent = s.fail;
            document.getElementById('stDone').textContent = s.done + ' / ' + s.total;
            document.getElementById('stCurrent').textContent = s.current || '';
            const pct = Math.round((s.done / Math.max(1, s.total)) * 100);
            document.getElementById('bar').style.width = pct + '%';
            if (s.finished) {
                const stopped = s.stopped ? ' (متوقفة يدويًا)' : '';
                document.getElementById('stState').innerHTML = '<span class="badge bg-' + (s.stopped ? 'secondary' : 'success') + ' fs-6">مكتملة' + stopped + '</span>';
                document.getElementById('btnStop').style.display = 'none';
                if (s.errors && s.errors.length) {
                    let el = '<div class="mt-2 small text-danger">أخطاء تيليجرام: ' + s.errors.length + '</div>';
                    const list = s.errors.slice(0, 15).map(e => '<div>' + e.name + ' — <span dir="ltr">' + e.phone + '</span></div>').join('');
                    document.getElementById('stState').innerHTML += '<div class="mt-2">' + list + '</div>';
                }
                return;
            }
            setTimeout(poll, POLL_MS);
        })
        .catch(() => {
            missingTries++;
            if (missingTries <= 3) setTimeout(poll, POLL_MS);
        });
}
poll();
</script>

<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>