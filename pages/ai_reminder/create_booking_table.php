<?php
$pdo = new PDO('mysql:host=localhost;dbname=MMC_DB', 'root', '');
$pdo->exec("
CREATE TABLE IF NOT EXISTS `booking_sessions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `chat_id` varchar(50) NOT NULL,
  `patient_id` int DEFAULT NULL,
  `step` varchar(50) NOT NULL DEFAULT 'START',
  `data` text,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
echo "✅ Table created\n";
