<?php
// توجيه إلى صفحة تسجيل الدخول الموحدة
$params = [];
if (isset($_GET['expired'])) $params[] = 'expired=' . (int)$_GET['expired'];
if (isset($_GET['inactive'])) $params[] = 'inactive=' . (int)$_GET['inactive'];
if (isset($_GET['logout'])) $params[] = 'logout=' . (int)$_GET['logout'];
$query = $params ? '?' . implode('&', $params) : '';
header('Location: login.php' . $query);
exit;
