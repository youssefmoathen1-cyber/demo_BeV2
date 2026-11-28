<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

$logFile = __DIR__ . '/../../logs/whatsapp_webhook.log';
$messages = [];

if (is_file($logFile)) {
    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $parts = explode(' ', $line, 2);
        $ts = $parts[0] . ' ' . ($parts[1] ?? '');
        $jsonStart = strpos($line, '{');
        if ($jsonStart === false) continue;
        $json = substr($line, $jsonStart);
        $data = json_decode($json, true);
        if (!is_array($data)) continue;
        foreach ($data['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                foreach ($value['messages'] ?? [] as $m) {
                    $from = $m['from'] ?? '';
                    $text = $m['text']['body'] ?? ($m['type'] ?? '');
                    $msgTs = isset($m['timestamp']) ? date('Y-m-d H:i:s', (int)$m['timestamp']) : '';
                    $messages[] = [
                        'time' => $msgTs ?: $ts,
                        'from' => $from,
                        'text' => $text,
                        'type' => $m['type'] ?? 'text',
                    ];
                }
            }
        }
    }
}
$messages = array_reverse($messages);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<title>صندوق وارد WhatsApp</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.rtl.min.css">
</head>
<body class="p-3">
<div class="container">
<h3>صندوق وارد WhatsApp (Meta Cloud API)</h3>
<p class="text-muted">المصدر: logs/whatsapp_webhook.log</p>
<?php if (empty($messages)): ?>
    <div class="alert alert-info">لا توجد رسائل واردة.</div>
<?php else: ?>
    <table class="table table-striped table-sm">
        <thead><tr><th>الوقت</th><th>من</th><th>النوع</th><th>النص</th></tr></thead>
        <tbody>
        <?php foreach ($messages as $m): ?>
            <tr>
                <td><?php echo htmlspecialchars($m['time']); ?></td>
                <td><?php echo htmlspecialchars($m['from']); ?></td>
                <td><?php echo htmlspecialchars($m['type']); ?></td>
                <td><?php echo nl2br(htmlspecialchars($m['text'])); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
</div>
</body>
</html>