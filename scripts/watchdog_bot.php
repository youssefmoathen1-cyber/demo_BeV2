<?php
/**
 * Watchdog for polling_bot.php (ai_reminder only - bot_mmc merged)
 * يُشغّل من Task Scheduler كل دقيقة
 * يتحقق إن كان polling_bot.php يعمل بالفعل، وإن لم يكن يشغّله
 * ملاحظة: webhook هو الوضع الأساسي، polling احتياطي فقط
 */
// أوامر tasklist/start خاصة بـ Windows؛ على Linux يُدار البوت عبر Webhook
if (stripos(PHP_OS, 'WIN') !== 0) {
    exit(0);
}

$botScript = __DIR__ . '/../pages/ai_reminder/polling_bot.php';
$pidFile = __DIR__ . '/../pages/ai_reminder/polling_bot.pid';
// Auto-detect PHP binary path (fallback to PATH)
$phpPath = defined('PHP_BINARY') ? PHP_BINARY : (getenv('PHP_BINARY') ?: (getenv('PHP_PHAR') ?: 'php'));
if (!$phpPath || $phpPath === 'php') {
    // Try to find php.exe in common WAMP paths
    $candidates = [
        'C:\wamp64\bin\php\php8.3.14\php.exe',
        'C:\wamp64\bin\php\php8.2.0\php.exe',
        'C:\wamp64\bin\php\php8.1.0\php.exe',
        'C:\wamp64\bin\php\php8.0.0\php.exe',
        'C:\xampp\php\php.exe',
    ];
    foreach ($candidates as $candidate) {
        if (file_exists($candidate)) {
            $phpPath = $candidate;
            break;
        }
    }
}

// تحقق من وجود ملف PID والعملية
if (file_exists($pidFile)) {
    $oldPid = trim(file_get_contents($pidFile));
    if ($oldPid) {
        $out = [];
        exec("tasklist /fi \"PID eq $oldPid\" /fo csv 2>nul", $out);
        if (count($out) > 1 && strpos(implode('', $out), 'php.exe') !== false) {
            exit(0); // العملية تعمل بالفعل
        }
    }
}

// تشغيل البوت في الخلفية
$cmd = sprintf('start /b "" "%s" "%s"', $phpPath, $botScript);
pclose(popen($cmd, 'r'));

echo '[' . date('Y-m-d H:i:s') . "] Bot started\n";