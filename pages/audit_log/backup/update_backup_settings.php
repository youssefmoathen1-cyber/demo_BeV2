<?php
// pages/backup/check_backup_folder.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once '../../config/config.php';

checkPermission('backup', 'manage');

$backupFolder = dirname(__DIR__, 4) . '/becenter_private_backups/';
$response = ['success' => true, 'message' => ''];

try {
    // التحقق من وجود المجلد
    if (!file_exists($backupFolder)) {
        if (!mkdir($backupFolder, 0777, true)) {
            throw new Exception("فشل في إنشاء مجلد النسخ الاحتياطية");
        }
        $response['message'] = "تم إنشاء مجلد النسخ الاحتياطية بنجاح";
    }

    // التحقق من قابلية الكتابة
    if (!is_writable($backupFolder)) {
        if (!chmod($backupFolder, 0777)) {
            throw new Exception("مجلد النسخ الاحتياطية غير قابل للكتابة");
        }
    }

    // إنشاء ملف .htaccess للحماية
    $htaccessFile = $backupFolder . '.htaccess';
    if (!file_exists($htaccessFile)) {
        $htaccessContent = "Deny from all\n";
        file_put_contents($htaccessFile, $htaccessContent);
    }

    // إنشاء ملف index.html فارغ
    $indexFile = $backupFolder . 'index.html';
    if (!file_exists($indexFile)) {
        file_put_contents($indexFile, '<!DOCTYPE html><html><head><title>ممنوع الوصول</title></head><body></body></html>');
    }

    $response['message'] = "مجلد النسخ الاحتياطية جاهز للعمل";

} catch (Exception $e) {
    $response['success'] = false;
    $response['message'] = 'System error. Check logs.';
}

header('Content-Type: application/json');
echo json_encode($response);