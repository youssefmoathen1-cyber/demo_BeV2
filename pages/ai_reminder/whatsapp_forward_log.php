<?php
/**
 * Endpoint لتسجيل الرسائل المُعاد توجيهها من gateway (Baileys multi-session)
 * POST JSON, header X-Gateway-Token
 * لا يتطلب جلسة (API public entry)
 */
define('MMC_API_PUBLIC_ENTRY', true);
require_once dirname(__DIR__, 2) . '/config/env.php';

// DB config from env
$dbHost = defined('DB_HOST') ? DB_HOST : (getenv('DB_HOST') ?: 'localhost');
$dbName = defined('DB_NAME') ? DB_NAME : (getenv('DB_NAME') ?: 'if0_42108510_mmc');
$dbUser = defined('DB_USER') ? DB_USER : (getenv('DB_USER') ?: 'root');
$dbPass = defined('DB_PASS') ? DB_PASS : (getenv('DB_PASS') ?: '');
$dbCharset = defined('DB_CHARSET') ? DB_CHARSET : (getenv('DB_CHARSET') ?: 'utf8mb4');

header('Content-Type: application/json; charset=utf-8');

try {
    $dsn = "mysql:host=$dbHost;dbname=$dbName;charset=$dbCharset";
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'db_connect', 'detail' => $e->getMessage()]);
    exit;
}

$token = $_SERVER['HTTP_X_GATEWAY_TOKEN'] ?? '';

// token validation: env GATEWAY_TOKEN OR system_settings whatsapp_forward_token
$expected = getenv('GATEWAY_TOKEN') ?: '';
$settingToken = '';
try {
    $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key='whatsapp_forward_token' LIMIT 1");
    $st->execute();
    $settingToken = (string)$st->fetchColumn();
} catch (Throwable $e) {}
$authorized = false;
if ($token !== '' && ($token === $expected || ($settingToken !== '' && $token === $settingToken))) {
    $authorized = true;
}
if (!$authorized && $expected === '' && $settingToken === '') {
    // dev mode (no token configured): accept
    $authorized = true;
}
if (!$authorized) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) { $data = $_POST; }

$sourceNumber  = preg_replace('/[^0-9]/', '', (string)($data['source_number'] ?? ''));
$senderJid     = (string)($data['sender_jid'] ?? '');
$pushName      = (string)($data['push_name'] ?? '');
$msgType       = (string)($data['message_type'] ?? 'text');
$body          = (string)($data['body'] ?? '');
$mediaMime     = (string)($data['media_mime'] ?? '');
$mediaFilename = (string)($data['media_filename'] ?? '');
$ts            = (string)($data['timestamp'] ?? date('Y-m-d H:i:s'));

// prefer explicit sender_phone from gateway (resolves LID -> phone)
$senderPhoneFull = preg_replace('/[^0-9]/', '', (string)($data['sender_phone'] ?? ''));
$lid = trim((string)($data['lid'] ?? ''));
// if sender_jid is a LID, capture it
if ($lid === '' && strpos($senderJid, '@lid') !== false) {
    $lid = preg_replace('/[^0-9]/', '', str_replace('@lid', '', $senderJid));
}
if ($senderPhoneFull === '') {
    $senderPhoneFull = preg_replace('/[^0-9]/', '', str_replace('@s.whatsapp.net', '', $senderJid));
    $senderPhoneFull = preg_replace('/[^0-9]/', '', str_replace('@lid', '', $senderPhoneFull));
}

// LID -> phone resolution via mapping table
if (strlen($senderPhoneFull) > 13 && $lid !== '') {
    try {
        $st = $pdo->prepare("SELECT phone, patient_name FROM whatsapp_lid_mapping WHERE lid = ? LIMIT 1");
        $st->execute([$lid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['phone'])) {
            $senderPhoneFull = preg_replace('/[^0-9]/', '', $row['phone']);
            if (empty($patientName) && !empty($row['patient_name'])) $patientName = $row['patient_name'];
        }
    } catch (Throwable $e) {}
}

// upsert mapping if we have both lid and a resolved (short) phone
if ($lid !== '' && strlen($senderPhoneFull) <= 13 && strlen($senderPhoneFull) >= 9) {
    try {
        $st = $pdo->prepare("INSERT INTO whatsapp_lid_mapping (lid, phone) VALUES (?, ?) ON DUPLICATE KEY UPDATE phone = VALUES(phone), updated_at = NOW()");
        $st->execute([$lid, $senderPhoneFull]);
    } catch (Throwable $e) {}
}

// lookup patient by phone/mobile (last 9 digits)
$patientId = null;
$patientName = null;
try {
    $stmt = $pdo->query("SELECT id, first_name, last_name, phone, mobile FROM patients");
    $needle = strlen($senderPhoneFull) >= 9 ? substr($senderPhoneFull, -9) : $senderPhoneFull;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        foreach (['phone', 'mobile'] as $col) {
            $p = preg_replace('/[^0-9]/', '', (string)$row[$col]);
            if ($p !== '' && strlen($p) >= 9 && substr($p, -9) === $needle) {
                $patientId = (int)$row['id'];
                $patientName = trim($row['first_name'] . ' ' . $row['last_name']);
                break 2;
            }
        }
    }
} catch (Throwable $e) {}

// Auto-match by pushName if patient not found (LID fallback)
if ($patientId === null && $pushName !== '') {
    try {
        $pn = trim($pushName);
        $stmt = $pdo->prepare("SELECT id, first_name, last_name FROM patients WHERE LOWER(TRIM(CONCAT(first_name, ' ', last_name))) = LOWER(?) OR LOWER(TRIM(first_name)) = LOWER(?) OR LOWER(TRIM(last_name)) = LOWER(?) LIMIT 1");
        $stmt->execute([$pn, $pn, $pn]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $patientId = (int)$row['id'];
            $patientName = trim($row['first_name'] . ' ' . $row['last_name']);
        }
    } catch (Throwable $e) {}
}

// If still unresolved LID, mark patient_name accordingly
if ($patientId === null && strlen($senderPhoneFull) > 13) {
    $patientName = 'غير مسجل (LID)';
}

// insert log
try {
    $ins = $pdo->prepare("INSERT INTO whatsapp_forwards
        (source_number, sender_jid, sender_phone, push_name, patient_id, patient_name, message_type, body, media_mime, media_filename, forwarded_at, status)
        VALUES (?,?,?,?,?,?,?,?,?,?,?, 'forwarded')");
    $ins->execute([
        $sourceNumber, $senderJid, $senderPhoneFull, $pushName, $patientId, $patientName,
        in_array($msgType, ['text','image','audio','document','video','sticker']) ? $msgType : 'other',
        $body, $mediaMime ?: null, $mediaFilename ?: null,
        date('Y-m-d H:i:s', strtotime($ts) ?: time())
    ]);
    $logId = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'insert_failed', 'detail' => $e->getMessage()]);
    exit;
}

echo json_encode([
    'ok' => true,
    'log_id' => $logId,
    'patient_id' => $patientId,
    'patient_name' => $patientName,
    'push_name' => $pushName,
]);
