<?php
// index.php — مدخل النسخة التجريبية: يفتح تسجيل الدخول مباشرة
require_once __DIR__ . '/config/config.php';

header('Location: /auth/login.php', true, 302);
exit;
