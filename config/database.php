<?php
// config/database.php - تحميل config.php أولاً لقراءة .env
require_once __DIR__ . '/config.php';

class Database {
    public $pdo;
    
    public function __construct() {
        // إعادة استخدام الاتصال الموجود من config.php لتجنب فتح اتصالين
        global $pdo;
        if (isset($pdo) && $pdo instanceof PDO) {
            $this->pdo = $pdo;
            return;
        }
        try {
            $this->pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET,
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );
        } catch (PDOException $e) {
            error_log("خطأ في الاتصال بقاعدة البيانات: " . $e->getMessage());
            die("خطأ في الاتصال بقاعدة البيانات. الرجاء المحاولة لاحقاً.");
        }
    }
    
    public function getConnection() {
        return $this->pdo;
    }
}

$database = new Database();
$pdo = $database->getConnection();
?>