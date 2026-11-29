<?php
/**
 * إعادة تفعيل تلقائي للحسابات المقفلة بسبب محاولات كلمة مرور فاشلة.
 * يُشغَّل كل دقيقة عبر Dokploy Schedules (أو cron).
 * المتغيرات: DB_HOST, DB_NAME, DB_USER, DB_PASS
 */
declare(strict_types=1);

$host = getenv('DB_HOST') ?: 'localhost';
$name = getenv('DB_NAME') ?: 'becenter_demo';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : '';

try {
    $pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    // نفس ساعة PHP المستخدمة عند تسجيل القفل (تجنّب فرق التوقيت مع MySQL NOW())
    $now = date('Y-m-d H:i:s');

    // المستخدمون: انتهت مدة الحظر => تصفير العداد وإزالة القفل
    $st = $pdo->prepare("UPDATE users SET login_attempts = 0, locked_until = NULL
                         WHERE locked_until IS NOT NULL AND locked_until <= ?");
    $st->execute([$now]);
    $users = $st->rowCount();

    // عناوين IP: انتهت مدة الحظر => تصفير العداد وإزالة الحظر
    $st = $pdo->prepare("UPDATE login_throttles SET attempts = 0, blocked_until = NULL
                         WHERE blocked_until IS NOT NULL AND blocked_until <= ?");
    $st->execute([$now]);
    $ips = $st->rowCount();

    echo date('Y-m-d H:i:s') . " — unlocked users: {$users}, IP throttles: {$ips}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . " — unlock failed: {$e->getMessage()}\n");
    exit(1);
}
