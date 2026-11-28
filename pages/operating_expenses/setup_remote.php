<?php
// Add test patient credit on remote server for testing
// Place in pages/operating_expenses/ and access via browser, then DELETE

require_once '../../config/config.php';

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET,
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    
    // Find a patient to add credit to
    $stmt = $pdo->query("SELECT id, patient_number, CONCAT_WS(' ', first_name, NULLIF(father_name,''), last_name) as name FROM patients WHERE deleted_at IS NULL LIMIT 5");
    $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "Available patients:\n";
    foreach ($patients as $p) {
        echo "  ID: {$p['id']}, Number: {$p['patient_number']}, Name: {$p['name']}\n";
    }
    
    // Check if patient_credits table exists
    $stmt = $pdo->query("SHOW TABLES LIKE 'patient_credits'");
    if ($stmt->rowCount() == 0) {
        echo "\npatient_credits table does not exist! Creating...\n";
        $pdo->exec("
            CREATE TABLE `patient_credits` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `patient_id` int(11) NOT NULL,
                `credit_usd` decimal(12,4) NOT NULL,
                `original_currency` varchar(10) DEFAULT 'USD',
                `original_amount` decimal(12,4) DEFAULT NULL,
                `original_rate` decimal(10,6) DEFAULT 1.000000,
                `source_receipt_id` int(11) DEFAULT NULL,
                `source_invoice_id` int(11) DEFAULT NULL,
                `status` enum('ACTIVE','PARTIAL','CONSUMED','CANCELLED') DEFAULT 'ACTIVE',
                `remaining_usd` decimal(12,4) DEFAULT 0.0000,
                `created_by` int(11) DEFAULT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                `updated_by` int(11) DEFAULT NULL,
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                `deleted_at` timestamp NULL DEFAULT NULL,
                `deleted_by` int(11) DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_patient_credits_patient` (`patient_id`),
                KEY `idx_patient_credits_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
        ");
        echo "Table created.\n";
        
        $pdo->exec("
            CREATE TABLE `patient_credit_consumptions` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `patient_credit_id` int(11) NOT NULL,
                `patient_id` int(11) NOT NULL,
                `invoice_id` int(11) DEFAULT NULL,
                `receivable_id` int(11) DEFAULT NULL,
                `amount_usd` decimal(12,4) NOT NULL,
                `created_by` int(11) DEFAULT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_patient_credit_consumptions_credit` (`patient_credit_id`),
                KEY `idx_patient_credit_consumptions_patient` (`patient_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
        ");
        echo "Consumptions table created.\n";
    }
    
    // Add test credit to first patient
    if (count($patients) > 0) {
        $patient = $patients[0];
        $patientId = $patient['id'];
        
        // Check existing
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(remaining_usd), 0) as total FROM patient_credits WHERE patient_id = ? AND status IN ('ACTIVE','PARTIAL') AND deleted_at IS NULL");
        $stmt->execute([$patientId]);
        $existing = (float)$stmt->fetchColumn();
        echo "\nPatient {$patient['patient_number']} existing credit: $existing\n";
        
        if ($existing < 100) {
            $stmt = $pdo->prepare("INSERT INTO patient_credits (patient_id, credit_usd, original_currency, original_amount, original_rate, source_receipt_id, source_invoice_id, status, remaining_usd, created_by, created_at) VALUES (?, 500, 'USD', 500, 1, NULL, NULL, 'ACTIVE', 500, 1, NOW())");
            $stmt->execute([$patientId]);
            echo "Added 500 USD credit to patient {$patient['patient_number']}\n";
        }
    }
    
    // Verify receivables table has transaction_type REFUND
    $stmt = $pdo->query("SHOW COLUMNS FROM receivables LIKE 'transaction_type'");
    $col = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($col && strpos($col['Type'], 'REFUND') === false) {
        echo "\nAdding REFUND to transaction_type enum...\n";
        $pdo->exec("ALTER TABLE `receivables` MODIFY COLUMN `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE') NOT NULL DEFAULT 'PAYMENT'");
        echo "Done.\n";
    }
    
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}