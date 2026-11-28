<?php
$env = getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? '');
$envCandidates = [];
if ($env === 'production') {
    $envCandidates = [dirname(__DIR__) . '/.env.production', dirname(__DIR__) . '/.env'];
} elseif ($env === 'development' || $env === 'local') {
    $envCandidates = [dirname(__DIR__) . '/.env.local', dirname(__DIR__) . '/.env'];
} else {
    // Auto-detect: prefer .env.production if .env.local absent (typical on server)
    if (file_exists(dirname(__DIR__) . '/.env.production') && !file_exists(dirname(__DIR__) . '/.env.local')) {
        $envCandidates = [dirname(__DIR__) . '/.env.production', dirname(__DIR__) . '/.env'];
    } else {
        $envCandidates = [dirname(__DIR__) . '/.env.local', dirname(__DIR__) . '/.env', dirname(__DIR__) . '/.env.production'];
    }
}
$envFile = null;
foreach ($envCandidates as $candidate) {
    if (file_exists($candidate)) {
        $envFile = $candidate;
        break;
    }
}
if ($envFile === null) {
    $envFile = dirname(__DIR__) . '/.env';
}

if (!file_exists($envFile)) {
    error_log('config/env.php: .env file not found at any of: ' . implode(', ', $envCandidates));
    return;
}

$lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#') continue;
    if (strpos($line, '=') !== false) {
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value, " \t\"'");
        putenv("$key=$value");
        $_ENV[$key] = $value;
        if (!defined($key)) define($key, $value);
    }
}
