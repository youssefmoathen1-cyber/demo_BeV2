<?php
define('APP_NAME', 'مركز التصوير الطبي الحديث');
define('APP_VERSION', '2.0');

// Auto-detect base URL (override by defining APP_URL before this file)
if (!defined('APP_URL')) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scriptDir = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
    $scriptDir = $scriptDir !== '/' ? $scriptDir : '';
    define('APP_URL', "{$protocol}://{$host}{$scriptDir}/");
}

define('DEFAULT_LANGUAGE', 'ar');
define('SESSION_TIMEOUT', 30); // minutes
define('MAX_LOGIN_ATTEMPTS', 5);
define('UPLOAD_DIR', __DIR__ . '/../uploads/');
define('BACKUP_DIR', dirname(__DIR__, 2) . '/becenter_private_backups/');

date_default_timezone_set('Asia/Damascus');
