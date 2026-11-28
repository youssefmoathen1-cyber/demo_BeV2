<?php
/**
 * ترحيل آمن (idempotent) لإضافة أعمدة الطباعة إلى جدول receivables:
 *   printed_at  DATETIME NULL
 *   printed_by  INT NULL
 *   INDEX idx_printed_at
 *
 * التشغيل: php migrations/run_receivables_print_audit.php
 * لا يعتمد على جلسة أو إعادة توجيه.
 */

if (ob_get_level()) ob_end_clean();

$envFile = __DIR__ . '/../.env';
$db = [
    'host'    => 'localhost',
    'name'    => 'mmc_db',
    'user'    => 'root',
    'pass'    => '',
    'charset' => 'utf8mb4',
];

if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (preg_match('/^DB_(HOST|NAME|USER|PASS|CHARSET)\s*=\s*(.*)$/i', $line, $m)) {
            $db[strtolower($m[1])] = trim($m[2], "\"' ");
        }
    }
}

foreach (['DB_HOST' => 'host', 'DB_NAME' => 'name', 'DB_USER' => 'user', 'DB_PASS' => 'pass', 'DB_CHARSET' => 'charset'] as $env => $key) {
    if (getenv($env) !== false && getenv($env) !== '') {
        $db[$key] = getenv($env);
    }
}

header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = new PDO(
        "mysql:host={$db['host']};dbname={$db['name']};charset={$db['charset']}",
        $db['user'],
        $db['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    http_response_code(503);
    die("ERROR: تعذّر الاتصال بقاعدة البيانات: " . $e->getMessage() . "\n");
}

/** هل العمود موجود؟ */
function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare("
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1
    ");
    $stmt->execute([$table, $column]);
    return (bool)$stmt->fetchColumn();
}

/** هل الفهرس موجود؟ */
function indexExists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare("
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1
    ");
    $stmt->execute([$table, $index]);
    return (bool)$stmt->fetchColumn();
}

echo "DB: {$db['name']} on {$db['host']}\n";

if (!columnExists($pdo, 'receivables', 'printed_at')) {
    $pdo->exec("ALTER TABLE receivables ADD COLUMN printed_at DATETIME NULL AFTER updated_at");
    echo "ADDED receivables.printed_at\n";
} else {
    echo "SKIP receivables.printed_at (exists)\n";
}

if (!columnExists($pdo, 'receivables', 'printed_by')) {
    $pdo->exec("ALTER TABLE receivables ADD COLUMN printed_by INT NULL AFTER printed_at");
    echo "ADDED receivables.printed_by\n";
} else {
    echo "SKIP receivables.printed_by (exists)\n";
}

if (!indexExists($pdo, 'receivables', 'idx_printed_at')) {
    try {
        $pdo->exec("ALTER TABLE receivables ADD INDEX idx_printed_at (printed_at)");
        echo "ADDED INDEX idx_printed_at\n";
    } catch (PDOException $e) {
        echo "WARN index: " . $e->getMessage() . "\n";
    }
} else {
    echo "SKIP INDEX idx_printed_at (exists)\n";
}

echo "DONE\n";
