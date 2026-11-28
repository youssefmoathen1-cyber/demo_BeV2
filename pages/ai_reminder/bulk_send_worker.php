<?php
/**
 * عامل إرسال الرسائل الجماعية للمرضى (CLI فقط).
 * CLI: php bulk_send_worker.php <jobId>
 * يقرأ ملف الوظيفة من logs/bulk/<jobId>.json ويكتب التقدم في logs/bulk/<jobId>.status.json
 * يطبّق مهلة (delay) بين كل مريض وآخر لتجنب حظر واتساب.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$jobId = (string)($argv[1] ?? '');
if ($jobId === '' || !preg_match('/^[A-Za-z0-9_]{8,60}$/', $jobId)) {
    fwrite(STDERR, "bad job id\n");
    exit(1);
}

require_once __DIR__ . '/../../config/env.php';
$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
require_once __DIR__ . '/../../includes/whatsapp_notifier.php';

$dir = dirname(__DIR__, 2) . '/logs/bulk';
$jobFile = $dir . '/' . $jobId . '.json';
if (!is_file($jobFile)) {
    fwrite(STDERR, "job file missing: $jobFile\n");
    exit(1);
}
$job = json_decode((string)file_get_contents($jobFile), true);
if (!is_array($job)) {
    fwrite(STDERR, "bad job json\n");
    exit(1);
}

$statusFile = $dir . '/' . $jobId . '.status.json';
$cancelFile = $dir . '/' . $jobId . '.cancel';

$delay = max(3, (int)($job['delay'] ?? 8));
$images = array_values(array_filter(array_map('strval', $job['images'] ?? [])));
$template = (string)($job['message'] ?? '');
$recipients = $job['recipients'] ?? [];
if (!is_array($recipients)) $recipients = [];

@unlink($cancelFile);

$st = [
    'job'      => $jobId,
    'total'    => count($recipients),
    'done'     => 0,
    'ok'       => 0,
    'fail'     => 0,
    'current'  => '',
    'started'  => date('c'),
    'finished' => null,
    'stopped'  => false,
    'errors'   => [],
];
file_put_contents($statusFile, json_encode($st, JSON_UNESCAPED_UNICODE));

foreach ($recipients as $r) {
    if (file_exists($cancelFile)) {
        $st['stopped'] = true;
        break;
    }

    $name = trim((string)($r['name'] ?? ''));
    $phone = (string)($r['phone'] ?? '');
    if ($phone === '') {
        $st['done']++;
        $st['fail']++;
        continue;
    }

    $msg = str_replace(['{name}', '{phone}'], [$name !== '' ? $name : 'صديقنا', $phone], $template);
    $ch  = waPatientMessageChannels($msg, $r['telegram_chat_id'] ?? null);

    $qid     = 0;
    $waOk    = false;
    $tgOk    = false;
    $errPart = [];

    if (!empty($ch['telegram'])) {
        try {
            if (!empty($images)) {
                foreach ($images as $i => $img) {
                    $cap = $i === 0 ? $ch['telegram'] : '';
                    $tgOk = tgSendPhoto($pdo, $r['telegram_chat_id'], $img, $cap);
                    if (!$tgOk) break;
                }
            } else {
                $tgOk = tgSendMessage($pdo, $r['telegram_chat_id'], $ch['telegram']);
            }
        } catch (Exception $e) {
            error_log("bulk tg error: " . $e->getMessage());
        }
        if (!$tgOk) {
            $errPart[] = 'telegram';
        }
    }

    if (empty($ch['telegram']) || !$tgOk) {
        try {
            if (!empty($images)) {
                $qid = waSendWithImages($pdo, $phone, $ch['whatsapp'], $images, 'BULK');
                $qq  = $pdo->query("SELECT status FROM whatsapp_queue WHERE id = " . (int)$qid)->fetchColumn();
                $waOk = ($qq === 'SENT');
            } else {
                $qid = enqueueWhatsApp($pdo, $phone, $ch['whatsapp'], 'BULK');
                if (waSendNow($pdo, $phone, $ch['whatsapp'])) {
                    markWhatsAppSent($pdo, $qid);
                    $waOk = true;
                } else {
                    markWhatsAppFailed($pdo, $qid, 'Bulk send failed');
                }
            }
        } catch (Exception $e) {
            error_log("bulk wa error: " . $e->getMessage());
        }
        if (!$waOk) {
            $errPart[] = 'whatsapp';
        }
    }

    $st['done']++;
    if ($waOk || $tgOk) {
        $st['ok']++;
    } else {
        $st['fail']++;
    }
    foreach ($errPart as $part) {
        if (count($st['errors']) < 100) {
            $st['errors'][] = ['phone' => $phone, 'name' => $name, 'part' => $part];
        }
    }
    $st['current'] = ($name !== '' ? $name : $phone);
    file_put_contents($statusFile, json_encode($st, JSON_UNESCAPED_UNICODE));

    if ($delay > 0) {
        usleep((int)($delay * 1000000));
    }
}

$st['finished'] = date('c');
file_put_contents($statusFile, json_encode($st, JSON_UNESCAPED_UNICODE));
echo "DONE ok={$st['ok']} fail={$st['fail']}\n";
exit(0);