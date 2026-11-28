<?php
$pdo = new PDO('mysql:host=localhost;dbname=MMC_db;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$file = __DIR__ . '/2026_06_04_shift_system.sql';
$sql = file_get_contents($file);
if ($sql === false) { echo "Failed to read $file\n"; exit(1); }

// Split by semicolons - careful with stored procedure syntax
$statements = explode(";\n", str_replace("\r\n", "\n", $sql));
$count = 0;
foreach ($statements as $stmt) {
    $stmt = trim($stmt);
    if (empty($stmt) || $stmt === 'SELECT 1') continue;
    try {
        $pdo->exec($stmt);
        $count++;
        $firstLine = mb_substr(str_replace("\n", ' ', $stmt), 0, 90);
        echo "OK: $firstLine" . PHP_EOL;
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        if (strpos($msg, 'Duplicate column') !== false || 
            strpos($msg, 'already exists') !== false ||
            strpos($msg, 'Duplicate key name') !== false) {
            echo "SKIP (already exists)" . PHP_EOL;
        } elseif (strpos($msg, 'Unknown table') !== false) {
            echo "SKIP (table not found)" . PHP_EOL;
        } else {
            echo "ERROR: $msg" . PHP_EOL;
            echo "  SQL: " . mb_substr($stmt, 0, 200) . PHP_EOL;
            exit(1);
        }
    }
}
echo PHP_EOL . "Migration complete. $count statements executed." . PHP_EOL;
