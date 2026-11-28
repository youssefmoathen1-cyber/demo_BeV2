<?php
require_once '../../config/config.php';
try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET,
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $stmt = $pdo->query("SELECT * FROM expense_categories WHERE category_code = 'PATIENT_REFUND'");
    $cat = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($cat) {
        echo "Category already exists: "; print_r($cat);
    } else {
        $stmt = $pdo->prepare("INSERT INTO expense_categories (category_code, category_name, category_name_ar, is_active) VALUES ('PATIENT_REFUND', 'Patient Refund', 'مرتجع لمريض', 1)");
        $stmt->execute();
        echo "Category created with ID: " . $pdo->lastInsertId();
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}