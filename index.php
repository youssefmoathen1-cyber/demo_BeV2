<?php
// index.php — Landing Page (Framer) + app.* redirect
define('PUBLIC_LANDING_PAGE', true);
require_once __DIR__ . '/config/config.php';

$__host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
// نطاق النظام (app.*) يفتح المشروع مباشرة
if (strpos($__host, 'app.') === 0) {
    header('Location: /pages/dashboard/dashboard.php', true, 302);
    exit;
}

// خدمة صفحة Landpage (Framer) كما هي
$htmlFile = __DIR__ . '/index.html';
if (is_file($htmlFile)) {
    header('Content-Type: text/html; charset=UTF-8');
    readfile($htmlFile);
    exit;
}

http_response_code(404);
echo 'Landing page not found.';
