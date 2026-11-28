<?php
// إدارة توجيه رسائل واتساب (multi-session)
define('MMC_API_PUBLIC_ENTRY', true);
require_once dirname(__DIR__, 2) . '/config/env.php';
require_once dirname(__DIR__, 2) . '/config/config.php';

$gatewayUrl = getenv('WHATSAPP_GATEWAY_URL') ?: 'http://127.0.0.1:3456';
$gatewayToken = getenv('GATEWAY_TOKEN') ?: '';
$csrfToken = $_SESSION['csrf_token'] ?? bin2hex(random_bytes(32));

function gwRequest($method, $path, $data = null, $query = []) {
    global $gatewayUrl, $gatewayToken;
    $url = rtrim($gatewayUrl, '/') . $path;
    if ($query) $url .= '?' . http_build_query($query);
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $headers = ['X-Gateway-Token: ' . $gatewayToken];
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            $headers[] = 'Content-Type: application/json';
        }
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode($resp, true);
    return ['code' => $code, 'data' => $json, 'raw' => $resp];
}

// handle actions
$action = $_POST['action'] ?? $_GET['action'] ?? '';
$msg = '';
$pairingNumber = $_GET['pairing'] ?? '';
$refresh = (int)($_GET['refresh'] ?? 10);
$allowedRefresh = [3,5,7,10,15,20,30,40,50,60,90,120,180,240];
if (!in_array($refresh, $allowedRefresh, true)) $refresh = 10;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($action === 'add_source') {
        $num = preg_replace('/[^0-9]/', '', $_POST['number'] ?? '');
        $useCode = !empty($_POST['use_pairing_code']);
        $r = gwRequest('POST', '/session/add', ['number' => $num, 'role' => 'source', 'pairingCode' => $useCode]);
        $msg = $r['data']['ok'] ? "تمت إضافة $num" : ('فشل: ' . ($r['data']['error'] ?? ''));
        if ($useCode && $r['data']['ok']) { $pairingNumber = $num; }
    } elseif ($action === 'set_primary') {
        $num = preg_replace('/[^0-9]/', '', $_POST['number'] ?? '');
        $useCode = !empty($_POST['use_pairing_code']);
        $r = gwRequest('POST', '/session/add', ['number' => $num, 'role' => 'primary', 'pairingCode' => $useCode]);
        $msg = $r['data']['ok'] ? "تم تعيين primary: $num" : ('فشل: ' . ($r['data']['error'] ?? ''));
        if ($useCode && $r['data']['ok']) { $pairingNumber = $num; }
    } elseif ($action === 'remove') {
        $num = preg_replace('/[^0-9]/', '', $_POST['number'] ?? '');
        $r = gwRequest('POST', '/session/remove', ['number' => $num]);
        $msg = $r['data']['ok'] ? "تم حذف $num" : ('فشل: ' . ($r['data']['error'] ?? ''));
    } elseif ($action === 'logout') {
        $num = preg_replace('/[^0-9]/', '', $_POST['number'] ?? '');
        $r = gwRequest('POST', '/logout', ['number' => $num]);
        $msg = $r['data']['ok'] ? "تم تسجيل الخروج $num" : ('فشل: ' . ($r['data']['error'] ?? ''));
    } elseif (in_array($action, ['gw_start','gw_stop','gw_restart'], true)) {
        $op = str_replace('gw_', '', $action);
        if ($op === 'start') {
            // gateway may be down -> use flag file for cron watchdog
            @file_put_contents('/www/wwwroot/becenter.co/cache/gw_start.flag', date('c'));
            $msg = 'تم طلب تشغيل البوابة — ستبدأ خلال 1 دقيقة (أو أعد تشغيل الـ cron).';
        } elseif ($op === 'stop') {
            $r = gwRequest('POST', '/stop', []);
            $msg = ($r['code'] === 200) ? 'تم إيقاف البوابة.' : ('فشل: ' . ($r['data']['error'] ?? $r['raw']));
        } elseif ($op === 'restart') {
            $r = gwRequest('POST', '/restart', []);
            $msg = ($r['code'] === 200) ? 'تمت إعادة تشغيل البوابة (انتظر ~5 ثواني).' : ('فشل: ' . ($r['data']['error'] ?? $r['raw']));
        }
    }
}

$status = gwRequest('GET', '/status');
$sessions = $status['data']['sessions'] ?? [];
$primary = $status['data']['primary'] ?? '';
$sources = $status['data']['sources'] ?? [];

// qr view
$qrNumber = $_GET['qr'] ?? '';
$qrData = null;
if ($qrNumber) {
    $qrData = gwRequest('GET', '/qr', null, ['number' => $qrNumber]);
}

// recent forwards (with filters + delete)
$pdo = $GLOBALS['pdo'] ?? null;
if (!$pdo) {
    try {
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (Throwable $e) { $pdo = null; }
}

// delete selected
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_selected') {
    $ids = array_filter(array_map('intval', (array)($_POST['ids'] ?? [])));
    if ($pdo && $ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        try { $pdo->prepare("DELETE FROM whatsapp_forwards WHERE id IN ($ph)")->execute($ids); $msg = "تم حذف " . count($ids) . " رسالة"; }
        catch (Throwable $e) { $msg = "فشل الحذف: " . $e->getMessage(); }
    }
}

// filters (GET)
$fDateFrom = trim($_GET['f_date_from'] ?? '');
$fDateTo   = trim($_GET['f_date_to'] ?? '');
$fSource   = trim($_GET['f_source'] ?? '');
$fSender   = trim($_GET['f_sender'] ?? '');
$fPatient  = trim($_GET['f_patient'] ?? '');
$fText     = trim($_GET['f_text'] ?? '');

$forwards = [];
if ($pdo) {
    try {
        $where = []; $params = [];
        if ($fDateFrom !== '') { $where[] = "forwarded_at >= ?"; $params[] = $fDateFrom . ' 00:00:00'; }
        if ($fDateTo !== '') { $where[] = "forwarded_at <= ?"; $params[] = $fDateTo . ' 23:59:59'; }
        if ($fSource !== '') { $where[] = "source_number LIKE ?"; $params[] = '%' . $fSource . '%'; }
        if ($fSender !== '') { $where[] = "sender_phone LIKE ?"; $params[] = '%' . $fSender . '%'; }
        if ($fPatient !== '') { $where[] = "patient_name LIKE ?"; $params[] = '%' . $fPatient . '%'; }
        if ($fText !== '') { $where[] = "body LIKE ?"; $params[] = '%' . $fText . '%'; }
        $sql = "SELECT * FROM whatsapp_forwards";
        if ($where) $sql .= " WHERE " . implode(' AND ', $where);
        $sql .= " ORDER BY forwarded_at DESC LIMIT 200";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $forwards = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<?php
$refreshParams = $_GET;
$refreshParams['refresh'] = $refresh;
$refreshUrl = '?' . http_build_query($refreshParams);
?>
<meta http-equiv="refresh" content="<?= $refresh ?>;url=<?= htmlspecialchars($refreshUrl) ?>">
<title>إدارة توجيه واتساب</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
</head>
<body class="p-4">
<div class="container-fluid">
<h3>إدارة توجيه رسائل واتساب</h3>
<div class="mb-3">
  <form method="get" class="d-inline">
    <?php foreach ($_GET as $k => $v): if ($k === 'refresh') continue; ?>
      <input type="hidden" name="<?=htmlspecialchars($k)?>" value="<?=htmlspecialchars($v)?>">
    <?php endforeach; ?>
    <label class="me-2">تحديث تلقائي كل:</label>
    <select name="refresh" class="form-select form-select-sm d-inline-block" style="width:auto" onchange="this.form.submit()">
      <?php foreach ([3,5,7,10,15,20,30,40,50,60,90,120,180,240] as $v): ?>
        <option value="<?= $v ?>" <?= $refresh === $v ? 'selected' : '' ?>><?= $v ?> ثانية</option>
      <?php endforeach; ?>
    </select>
  </form>
  <span class="text-muted small ms-2">الصفحة تُحدَّث كل <?= $refresh ?> ثانية</span>
</div>
<?php if ($msg): ?><div class="alert alert-info"><?=htmlspecialchars($msg)?></div><?php endif; ?>

<div class="row">
  <div class="col-md-6">
    <div class="card mb-3">
      <div class="card-header">تعيين الرقم الأساسي (Primary)</div>
      <div class="card-body">
        <form method="post">
          <input type="hidden" name="action" value="set_primary">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
          <input type="text" name="number" class="form-control mb-2" placeholder="963985379379" value="<?=htmlspecialchars($primary)?>">
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="use_pairing_code" value="1" id="pc_primary">
            <label class="form-check-label" for="pc_primary">استخدام رمز (Pairing Code) بدلاً من QR</label>
          </div>
          <button class="btn btn-primary btn-sm">تعيين</button>
        </form>
        <small>الحالي: <?=htmlspecialchars($primary ?: '—')?></small>
      </div>
    </div>

    <div class="card mb-3">
      <div class="card-header">إضافة رقم مصدر (قديم)</div>
      <div class="card-body">
        <form method="post">
          <input type="hidden" name="action" value="add_source">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
          <input type="text" name="number" class="form-control mb-2" placeholder="963XXXXXXXXX">
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="use_pairing_code" value="1" id="pc_source">
            <label class="form-check-label" for="pc_source">استخدام رمز (Pairing Code) بدلاً من QR</label>
          </div>
          <button class="btn btn-success btn-sm">إضافة</button>
        </form>
      </div>
    </div>

    <div class="card mb-3">
      <div class="card-header">تحكم بالبوابة (Gateway)</div>
      <div class="card-body">
        <form method="post" style="display:inline">
          <input type="hidden" name="action" value="gw_start">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
          <button class="btn btn-sm btn-success">تشغيل</button>
        </form>
        <form method="post" style="display:inline">
          <input type="hidden" name="action" value="gw_stop">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
          <button class="btn btn-sm btn-danger">إيقاف</button>
        </form>
        <form method="post" style="display:inline">
          <input type="hidden" name="action" value="gw_restart">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
          <button class="btn btn-sm btn-warning">إعادة تشغيل</button>
        </form>
      </div>
    </div>

    <div class="card mb-3">
      <div class="card-header">الجلسات</div>
      <div class="card-body">
        <table class="table table-sm">
          <thead><tr><th>الرقم</th><th>الدور</th><th>الحالة</th><th>إجراءات</th></tr></thead>
          <tbody>
          <?php foreach ($sessions as $num => $s): ?>
            <tr>
              <td><?=htmlspecialchars($num)?></td>
              <td><?=htmlspecialchars($s['role'])?></td>
              <td>
                <?php if ($s['connected']): ?><span class="badge bg-success">متصل</span>
                <?php elseif ($s['status']==='waiting_pairing'): ?><span class="badge bg-warning">بانتظار QR</span>
                <?php else: ?><span class="badge bg-secondary"><?=htmlspecialchars($s['status'])?></span><?php endif; ?>
              </td>
              <td>
                <?php if (!$s['connected']): ?>
                  <a href="?qr=<?=urlencode($num)?>" class="btn btn-sm btn-outline-primary">QR</a>
                <?php endif; ?>
                <form method="post" style="display:inline">
                  <input type="hidden" name="action" value="logout">
                  <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                  <input type="hidden" name="number" value="<?=htmlspecialchars($num)?>">
                  <button class="btn btn-sm btn-outline-warning">خروج</button>
                </form>
                <form method="post" style="display:inline" onsubmit="return confirm('حذف؟')">
                  <input type="hidden" name="action" value="remove">
                  <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                  <input type="hidden" name="number" value="<?=htmlspecialchars($num)?>">
                  <button class="btn btn-sm btn-outline-danger">حذف</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ($qrNumber): ?>
    <meta http-equiv="refresh" content="20;url=?qr=<?=urlencode($qrNumber)?>">
    <?php endif; ?>
    <?php
    // fetch pairing code if requested
    $pcData = null;
    if ($pairingNumber) {
        $pcData = gwRequest('GET', '/pairing-code', null, ['number' => $pairingNumber]);
    }
    ?>
    <?php if ($pairingNumber && $pcData): ?>
    <div class="card mb-3 border-info">
      <div class="card-header bg-info text-white">رمز الربط (Pairing Code) — <?=htmlspecialchars($pairingNumber)?></div>
      <div class="card-body text-center">
        <?php if (!empty($pcData['data']['code'])): ?>
          <h2 class="text-primary"><?=htmlspecialchars($pcData['data']['code'])?></h2>
          <p class="mt-2">أدخل هذا الرمز في WhatsApp: الإعدادات → الأجهزة المرتبطة → ربط برمز</p>
        <?php else: ?>
          <p>جاري توليد الرمز... <a href="?pairing=<?=urlencode($pairingNumber)?>">تحديث</a></p>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($qrData): ?>
    <div class="card mb-3">
      <div class="card-header">QR — <?=htmlspecialchars($qrNumber)?></div>
      <div class="card-body text-center">
        <?php if (!empty($qrData['data']['qr'])): ?>
          <img src="data:image/png;base64,<?=htmlspecialchars($qrData['data']['qr'])?>" style="max-width:300px">
          <p class="mt-2">ينتهي خلال <?= (int)($qrData['data']['expires_in'] ?? 0) ?> ثانية — الصفحة تُحدَّث تلقائياً</p>
        <?php else: ?>
          <p><?=htmlspecialchars($qrData['data']['message'] ?? 'لا يوجد QR — انقر "تحديث QR"')?></p>
        <?php endif; ?>
        <form method="post" style="display:inline">
          <input type="hidden" name="action" value="logout">
          <input type="hidden" name="number" value="<?=htmlspecialchars($qrNumber)?>">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
          <button class="btn btn-sm btn-warning mt-2">تحديث QR (إعادة توليد)</button>
        </form>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <div class="col-md-6">
    <!-- LID mapping -->
    <div class="card mb-3">
      <div class="card-header">ربط LID → رقم (للرسائل غير المُعرَّفة)</div>
      <div class="card-body">
        <?php
        // handle mapping save/delete
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_lid_map') {
            $lid = preg_replace('/[^0-9]/', '', $_POST['lid'] ?? '');
            $phone = preg_replace('/[^0-9]/', '', $_POST['phone'] ?? '');
            $pname = trim($_POST['patient_name'] ?? '');
            if ($lid !== '' && $phone !== '' && $pdo) {
                try {
                    $pdo->prepare("INSERT INTO whatsapp_lid_mapping (lid, phone, patient_name) VALUES (?,?,?) ON DUPLICATE KEY UPDATE phone=VALUES(phone), patient_name=VALUES(patient_name), updated_at=NOW()")->execute([$lid, $phone, $pname ?: null]);
                    $msg = "تم حفظ ربط $lid → $phone";
                } catch (Throwable $e) { $msg = "فشل: " . $e->getMessage(); }
            } else { $msg = "أدخل LID ورقم"; }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_lid_map') {
            $lid = preg_replace('/[^0-9]/', '', $_POST['lid'] ?? '');
            if ($lid !== '' && $pdo) {
                try { $pdo->prepare("DELETE FROM whatsapp_lid_mapping WHERE lid = ?")->execute([$lid]); $msg = "تم حذف $lid"; }
                catch (Throwable $e) { $msg = "فشل: " . $e->getMessage(); }
            }
        }
        $mappings = [];
        if ($pdo) { try { $mappings = $pdo->query("SELECT * FROM whatsapp_lid_mapping ORDER BY updated_at DESC")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {} }
        // unresolved LIDs from forwards
        $unresolved = [];
        if ($pdo) { try { $unresolved = $pdo->query("SELECT DISTINCT sender_phone FROM whatsapp_forwards WHERE (patient_name IS NULL OR patient_name = '') AND LENGTH(sender_phone) > 13 ORDER BY sender_phone")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) {} }
        ?>
        <?php if ($unresolved): ?>
          <div class="alert alert-warning py-2">
            LIDs غير مُعرَّفة: <?= implode(', ', array_map('htmlspecialchars', $unresolved)) ?>
          </div>
        <?php endif; ?>
        <form method="post" class="row g-2 mb-3">
          <input type="hidden" name="action" value="save_lid_map">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
          <div class="col-md-3"><input type="text" name="lid" class="form-control form-control-sm" placeholder="LID (أرقام)" required></div>
          <div class="col-md-3"><input type="text" name="phone" class="form-control form-control-sm" placeholder="رقم الهاتف" required></div>
          <div class="col-md-3"><input type="text" name="patient_name" class="form-control form-control-sm" placeholder="اسم المريض (اختياري)"></div>
          <div class="col-md-3"><button class="btn btn-sm btn-primary">حفظ الربط</button></div>
        </form>
        <?php if ($mappings): ?>
          <table class="table table-sm table-striped">
            <thead><tr><th>LID</th><th>Phone</th><th>Patient</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($mappings as $m): ?>
              <tr>
                <td><small><?=htmlspecialchars($m['lid'])?></small></td>
                <td><small><?=htmlspecialchars($m['phone'])?></small></td>
                <td><small><?=htmlspecialchars($m['patient_name'] ?: '—')?></small></td>
                <td>
                  <form method="post" style="display:inline">
                    <input type="hidden" name="action" value="delete_lid_map">
                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                    <input type="hidden" name="lid" value="<?=htmlspecialchars($m['lid'])?>">
                    <button class="btn btn-sm btn-outline-danger">حذف</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </div>

    <div class="card">
      <div class="card-header">آخر الرسائل المُعاد توجيهها</div>
      <div class="card-body">
        <!-- filters -->
        <form method="get" class="row g-2 mb-3">
          <div class="col-md-2"><input type="date" name="f_date_from" class="form-control form-control-sm" value="<?=htmlspecialchars($fDateFrom)?>" placeholder="من تاريخ"></div>
          <div class="col-md-2"><input type="date" name="f_date_to" class="form-control form-control-sm" value="<?=htmlspecialchars($fDateTo)?>" placeholder="إلى تاريخ"></div>
          <div class="col-md-2">
            <select name="f_source" class="form-select form-select-sm">
              <option value="">المصدر (الكل)</option>
              <?php
              if ($pdo) {
                  try {
                      $vals = $pdo->query("SELECT DISTINCT source_number FROM whatsapp_forwards WHERE source_number IS NOT NULL AND source_number <> '' ORDER BY source_number ASC")->fetchAll(PDO::FETCH_COLUMN);
                      foreach ($vals as $v) {
                          $sel = ($fSource === $v) ? 'selected' : '';
                          echo '<option value="' . htmlspecialchars($v) . '" ' . $sel . '>' . htmlspecialchars($v) . '</option>';
                      }
                  } catch (Throwable $e) {}
              }
              ?>
            </select>
          </div>
          <div class="col-md-2">
            <select name="f_sender" class="form-select form-select-sm">
              <option value="">المرسل (الكل)</option>
              <?php
              if ($pdo) {
                  try {
                      $vals = $pdo->query("SELECT DISTINCT sender_phone FROM whatsapp_forwards WHERE sender_phone IS NOT NULL AND sender_phone <> '' ORDER BY sender_phone ASC")->fetchAll(PDO::FETCH_COLUMN);
                      foreach ($vals as $v) {
                          $sel = ($fSender === $v) ? 'selected' : '';
                          echo '<option value="' . htmlspecialchars($v) . '" ' . $sel . '>' . htmlspecialchars($v) . '</option>';
                      }
                  } catch (Throwable $e) {}
              }
              ?>
            </select>
          </div>
          <div class="col-md-2">
            <select name="f_patient" class="form-select form-select-sm">
              <option value="">المريض (الكل)</option>
              <?php
              if ($pdo) {
                  try {
                      $vals = $pdo->query("SELECT DISTINCT patient_name FROM whatsapp_forwards WHERE patient_name IS NOT NULL AND patient_name <> '' ORDER BY patient_name ASC")->fetchAll(PDO::FETCH_COLUMN);
                      foreach ($vals as $v) {
                          $sel = ($fPatient === $v) ? 'selected' : '';
                          echo '<option value="' . htmlspecialchars($v) . '" ' . $sel . '>' . htmlspecialchars($v) . '</option>';
                      }
                  } catch (Throwable $e) {}
              }
              ?>
            </select>
          </div>
          <div class="col-md-2"><input type="text" name="f_text" class="form-control form-control-sm" value="<?=htmlspecialchars($fText)?>" placeholder="نص"></div>
          <div class="col-12">
            <button class="btn btn-sm btn-primary">تطبيق الفلتر</button>
            <a href="?" class="btn btn-sm btn-outline-secondary">مسح</a>
          </div>
        </form>

        <!-- bulk delete -->
        <form method="post" id="delForm" onsubmit="return confirm('حذف المحدد؟')">
          <input type="hidden" name="action" value="delete_selected">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
          <div class="mb-2">
            <button type="submit" class="btn btn-sm btn-danger">حذف المحدد</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="toggleAll()">تحديد الكل</button>
          </div>
          <div style="max-height:500px;overflow:auto">
            <table class="table table-sm table-striped">
              <thead><tr>
                <th><input type="checkbox" id="selectAll" onclick="toggleAll()"></th>
                <th>الوقت</th><th>المصدر</th><th>المرسل</th><th>المريض</th><th>الرسالة</th>
              </tr></thead>
              <tbody>
              <?php foreach ($forwards as $f): ?>
                <tr>
                  <td><input type="checkbox" name="ids[]" value="<?= (int)$f['id'] ?>" class="rowChk"></td>
                  <td><small><?=htmlspecialchars($f['forwarded_at'])?></small></td>
                  <td><small><?=htmlspecialchars($f['source_number'])?></small></td>
                  <td><small><?php if (!empty($f['sender_phone']) && strlen($f['sender_phone']) <= 13): ?><a href="https://wa.me/<?=htmlspecialchars($f['sender_phone'])?>" target="_blank" title="فتح في واتساب"><?=htmlspecialchars($f['sender_phone'])?></a><?php else: ?><?=htmlspecialchars($f['sender_phone'])?><?php endif; ?><br><?=htmlspecialchars($f['push_name'])?></small></td>
                  <td><small><?=htmlspecialchars($f['patient_name'] ?: 'غير مسجل')?></small></td>
                  <td><small><?=htmlspecialchars(mb_substr($f['body'],0,80))?></small></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </form>
        <script>
        function toggleAll() {
            const c = document.getElementById('selectAll').checked;
            document.querySelectorAll('.rowChk').forEach(x => x.checked = c);
        }
        </script>
      </div>
    </div>
  </div>
</div>
</div>
</body>
</html>
