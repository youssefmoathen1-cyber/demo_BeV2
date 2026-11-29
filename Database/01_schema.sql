
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!50503 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
DROP TABLE IF EXISTS `accounting_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_entries` (
  `id` int NOT NULL AUTO_INCREMENT,
  `reference_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `reference_id` int NOT NULL,
  `amount` decimal(12,2) DEFAULT '0.00',
  `entry_type` enum('DEBIT','CREDIT') COLLATE utf8mb4_general_ci NOT NULL,
  `description` text COLLATE utf8mb4_general_ci,
  `entry_date` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_reference` (`reference_type`,`reference_id`),
  KEY `idx_entry_date` (`entry_date`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `accounting_review_decisions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_review_decisions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `invoice_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `issue_type` varchar(30) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'overpaid / cancelled_paid / wrong_total',
  `decision` varchar(30) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘┘é╪▒╪د╪▒ ╪د┘┘à╪ز╪«╪░',
  `note` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪ر ╪د┘┘à╪ص╪د╪│╪ذ',
  `amount_usd` decimal(12,2) DEFAULT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪▒╪ز╪ذ╪╖ ╪ذ╪د┘┘é╪▒╪د╪▒',
  `receipt_id` int DEFAULT NULL COMMENT '╪│┘╪» ╪د┘╪▒╪»/╪د┘╪▒╪╡┘è╪» ╪د┘┘╪د╪ز╪ش',
  `created_by` int DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_by` int DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_case` (`invoice_id`,`issue_type`),
  KEY `idx_issue` (`issue_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `activity_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `activity_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `action` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `record_id` int DEFAULT NULL,
  `description` text COLLATE utf8mb4_general_ci,
  `ip_address` varchar(45) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `user_agent` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_action` (`action`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=198 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `appointment_instructions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `appointment_instructions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `appointment_id` int DEFAULT NULL,
  `doctor_id` int DEFAULT NULL,
  `instruction_text` text COLLATE utf8mb4_general_ci NOT NULL,
  `is_default` tinyint(1) DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_appointment_id` (`appointment_id`),
  KEY `idx_doctor_id` (`doctor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `appointment_services`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `appointment_services` (
  `id` int NOT NULL AUTO_INCREMENT,
  `appointment_id` int NOT NULL,
  `service_id` int NOT NULL,
  `quantity` int DEFAULT '1',
  `unit_price` decimal(10,2) DEFAULT '0.00',
  `total_price` decimal(10,2) DEFAULT '0.00',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_appointment` (`appointment_id`),
  KEY `idx_service` (`service_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `appointment_waiting_list`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `appointment_waiting_list` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL,
  `department_id` int NOT NULL,
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ ╪د┘┘à╪╖┘┘ê╪ذ ╪د┘╪ص╪ش╪▓ ╪╣┘╪»┘ç',
  `service_id` int DEFAULT NULL COMMENT '╪د┘╪ح╪ش╪▒╪د╪ة ╪د┘┘à╪╖┘┘ê╪ذ',
  `status` enum('WAITING','BOOKED','CANCELLED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'WAITING',
  `notes` text COLLATE utf8mb4_general_ci,
  `lead_days` int DEFAULT '7' COMMENT '╪╣╪»╪» ╪د┘╪ث┘è╪د┘à ╪د┘┘╪د╪ص┘é╪ر ┘╪ص╪ش╪▓ ╪د┘┘à┘ê╪╣╪»',
  `requested_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient` (`patient_id`),
  KEY `idx_status` (`status`),
  KEY `idx_doctor` (`doctor_id`),
  KEY `idx_department` (`department_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1484 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `appointments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `appointments` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `appointment_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘à┘ê╪╣╪»',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `department_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘é╪│┘à',
  `service_id` int NOT NULL DEFAULT '1' COMMENT '┘à╪╣╪▒┘ ╪د┘╪«╪»┘à╪ر',
  `appointment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à┘ê╪╣╪»',
  `appointment_time` time NOT NULL COMMENT '┘ê┘é╪ز ╪د┘┘à┘ê╪╣╪»',
  `appointment_datetime` datetime NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ┘ê┘ê┘é╪ز ╪د┘┘à┘ê╪╣╪» ┘à╪ش╪ز┘à╪╣┘è┘',
  `duration` int DEFAULT '30' COMMENT '╪د┘┘à╪»╪ر ╪ذ╪د┘╪»┘é╪د╪خ┘é',
  `status` enum('SCHEDULED','CONFIRMED','IN_PROGRESS','COMPLETED','CANCELLED','NO_SHOW') COLLATE utf8mb4_general_ci DEFAULT 'SCHEDULED' COMMENT '╪ص╪د┘╪ر ╪د┘┘à┘ê╪╣╪»',
  `reminder_sent` tinyint(1) NOT NULL DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪ح╪▒╪│╪د┘ ╪ز╪░┘â┘è╪▒',
  `appointment_type` enum('NEW','FOLLOW_UP','CHECKUP','EMERGENCY') COLLATE utf8mb4_general_ci DEFAULT 'NEW' COMMENT '┘┘ê╪╣ ╪د┘┘à┘ê╪╣╪»',
  `booking_source` enum('APP','TELEGRAM','WHATSAPP') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'APP',
  `source_type` enum('MANUAL','PROCEDURE_FOLLOWUP','SYSTEM') COLLATE utf8mb4_general_ci DEFAULT 'MANUAL' COMMENT '┘à╪╡╪»╪▒ ╪د┘┘à┘ê╪╣╪»',
  `source_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪╡╪»╪▒ (┘à╪س┘╪د┘ï ┘à╪╣╪▒┘ ╪د┘╪ح╪ش╪▒╪د╪ة)',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `cancellation_reason` text COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪ح┘╪║╪د╪ة',
  `cancelled_by` int DEFAULT NULL COMMENT '┘à┘ ╪ث┘╪║┘ë ╪د┘┘à┘ê╪╣╪»',
  `cancelled_at` datetime DEFAULT NULL COMMENT '┘à╪ز┘ë ╪ث┘┘╪║┘è ╪د┘┘à┘ê╪╣╪»',
  `referred_from_appointment_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪╣╪» ╪د┘┘à╪ص┘ê┘ّ┘ ┘à┘┘ç',
  `referred_to_doctor_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ ╪د┘┘à╪ص┘ê┘ّ┘ ╪ح┘┘è┘ç',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘ ╪د┘┘╪د╪╣┘à',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘',
  `treatment_plan_item_id` int DEFAULT NULL,
  `reminder_24h_sent` tinyint(1) NOT NULL DEFAULT '0',
  `reminder_1h_sent` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `appointment_number` (`appointment_number`),
  KEY `patient_id` (`patient_id`),
  KEY `doctor_id` (`doctor_id`),
  KEY `department_id` (`department_id`),
  KEY `idx_appointment_date` (`appointment_date`),
  KEY `idx_status` (`status`),
  KEY `idx_service_id` (`service_id`),
  KEY `idx_source_id` (`source_id`),
  KEY `idx_referred_to_doctor_id` (`referred_to_doctor_id`),
  KEY `idx_appt_date_status` (`appointment_date`,`status`),
  KEY `idx_appt_doctor` (`doctor_id`),
  CONSTRAINT `fk_appointments_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`),
  CONSTRAINT `fk_appointments_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `employees` (`id`),
  CONSTRAINT `fk_appointments_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=1023 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `attachments` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `attachment_uuid` varchar(36) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ╪د┘╪╣╪د┘┘à┘è ┘┘┘à╪▒┘┘é',
  `source_type` enum('MEDICAL_RECORD','PATIENT','LAB_REQUEST','VISIT_PROCEDURE','PRESCRIPTION','INVOICE','APPOINTMENT','WORK_HOURS') COLLATE utf8mb4_general_ci NOT NULL,
  `source_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪╡╪»╪▒',
  `employee_id` int DEFAULT NULL,
  `work_date` date DEFAULT NULL,
  `check_in` datetime DEFAULT NULL,
  `check_out` datetime DEFAULT NULL,
  `total_hours` decimal(5,2) DEFAULT '0.00',
  `overtime_hours` decimal(5,2) DEFAULT '0.00',
  `status` enum('PRESENT','ABSENT','LATE','HALF_DAY','VACATION','SICK_LEAVE') COLLATE utf8mb4_general_ci DEFAULT 'PRESENT',
  `approved_by` int DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `notes` text COLLATE utf8mb4_general_ci,
  `file_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à┘┘',
  `file_path` varchar(500) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘à╪│╪د╪▒ ╪د┘┘à┘┘',
  `file_type` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à┘┘',
  `file_size` int DEFAULT NULL COMMENT '╪ص╪ش┘à ╪د┘┘à┘┘',
  `mime_type` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê╪╣ MIME',
  `attachment_category` enum('IMAGE','DOCUMENT','LAB_RESULT','IMAGING','PRESCRIPTION','CONSENT_FORM','OTHER') COLLATE utf8mb4_general_ci DEFAULT 'OTHER' COMMENT '╪ز╪╡┘┘è┘ ╪د┘┘à╪▒┘┘é',
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘',
  `is_public` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘ê ╪╣╪د┘à',
  `uploaded_by` int DEFAULT NULL COMMENT '╪ز┘à ╪د┘╪▒┘╪╣ ╪ذ┘ê╪د╪│╪╖╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `attachment_uuid` (`attachment_uuid`),
  KEY `idx_source` (`source_type`,`source_id`),
  KEY `uploaded_by` (`uploaded_by`),
  KEY `idx_attachment_category` (`attachment_category`),
  KEY `idx_employee_id` (`employee_id`),
  KEY `idx_work_date` (`work_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `attendance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `attendance` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `work_date` date NOT NULL,
  `check_in` datetime DEFAULT NULL,
  `check_out` datetime DEFAULT NULL,
  `status` enum('present','absent','late','early_leave','holiday','half_day','off_day') COLLATE utf8mb4_general_ci DEFAULT 'present',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_employee_date` (`employee_id`,`work_date`),
  KEY `employee_id` (`employee_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `audit_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_log` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `action` enum('INSERT','UPDATE','DELETE','VIEW') COLLATE utf8mb4_general_ci NOT NULL,
  `table_name` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `record_id` int NOT NULL,
  `old_data` longtext COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_table_name` (`table_name`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `audit_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_logs` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `user_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à',
  `action` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪ح╪ش╪▒╪د╪ة ╪د┘┘à┘┘╪░',
  `table_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪ش╪»┘ê┘',
  `record_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪│╪ش┘',
  `old_values` longtext COLLATE utf8mb4_general_ci COMMENT '╪د┘┘é┘è┘à ╪د┘┘é╪»┘è┘à╪ر',
  `new_values` longtext COLLATE utf8mb4_general_ci COMMENT '╪د┘┘é┘è┘à ╪د┘╪ش╪»┘è╪»╪ر',
  `ip_address` varchar(45) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪╣┘┘ê╪د┘ IP',
  `user_agent` text COLLATE utf8mb4_general_ci COMMENT '╪ذ┘è╪د┘╪د╪ز ╪د┘┘à╪ز╪╡┘╪ص',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_action` (`action`)
) ENGINE=InnoDB AUTO_INCREMENT=17303 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_adv_norm_20261108_134250`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_adv_norm_20261108_134250` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_logs` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `backup_type` enum('AUTO','MANUAL') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘┘╪│╪«',
  `backup_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ┘à┘┘ ╪د┘┘╪│╪«',
  `backup_date` datetime NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪│╪«',
  `status` enum('IN_PROGRESS','SUCCESS','FAILED') COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪ص╪د┘╪ر ╪د┘┘╪│╪«',
  `file_path` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪د╪▒ ╪د┘┘à┘┘',
  `file_size` bigint DEFAULT NULL COMMENT '╪ص╪ش┘à ╪د┘┘à┘┘',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_adv_20261108_131104`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_adv_20261108_131104` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_adv_20261108_131321`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_adv_20261108_131321` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_adv_20261108_132253`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_adv_20261108_132253` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_exadv_20261108_132413`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_exadv_20261108_132413` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_exc_20261108_132502`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_exc_20261108_132502` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_inv_20261108_123806`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_inv_20261108_123806` (
  `id` int NOT NULL DEFAULT '0',
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `doctor_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ/╪د┘┘à╪╣╪د┘╪ش (╪╖╪ذ┘è╪ذ╪î ┘┘┘è╪î ┘à┘à╪▒╪╢) ┘à┘ ╪ش╪»┘ê┘ ╪د┘┘à┘ê╪╕┘┘è┘',
  `invoice_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `due_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `subtotal` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ش┘à┘ê╪╣ ╪د┘╪ش╪▓╪خ┘è',
  `tax_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╢╪▒┘è╪ذ╪ر',
  `discount_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪«╪╡┘à',
  `total_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `paid_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `remaining_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è',
  `is_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪د┘╪»┘╪╣ ╪ذ╪د┘┘â╪د┘à┘',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `status` enum('DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'DRAFT' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `direction` enum('INCOMING') COLLATE utf8mb4_general_ci DEFAULT 'INCOMING' COMMENT '╪د╪ز╪ش╪د┘ç ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `is_installment` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘è ╪╣┘┘ë ╪ث┘é╪│╪د╪╖',
  `installment_plan` text COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘╪ث┘é╪│╪د╪╖',
  `discount_percentage` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪«╪╡┘à',
  `discount_reason` text COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪«╪╡┘à',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `printed_count` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪▒╪د╪ز ╪╖╪ذ╪د╪╣╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `first_printed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ث┘ê┘ ╪╖╪ذ╪د╪╣╪ر',
  `is_locked` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à┘é┘┘╪ر ╪ذ╪╣╪» ╪د┘╪╖╪ذ╪د╪╣╪ر',
  `treatment_plan_id` int DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_inv_20261108_124210`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_inv_20261108_124210` (
  `id` int NOT NULL DEFAULT '0',
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `doctor_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ/╪د┘┘à╪╣╪د┘╪ش (╪╖╪ذ┘è╪ذ╪î ┘┘┘è╪î ┘à┘à╪▒╪╢) ┘à┘ ╪ش╪»┘ê┘ ╪د┘┘à┘ê╪╕┘┘è┘',
  `invoice_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `due_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `subtotal` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ش┘à┘ê╪╣ ╪د┘╪ش╪▓╪خ┘è',
  `tax_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╢╪▒┘è╪ذ╪ر',
  `discount_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪«╪╡┘à',
  `total_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `paid_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `remaining_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è',
  `is_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪د┘╪»┘╪╣ ╪ذ╪د┘┘â╪د┘à┘',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `status` enum('DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'DRAFT' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `direction` enum('INCOMING') COLLATE utf8mb4_general_ci DEFAULT 'INCOMING' COMMENT '╪د╪ز╪ش╪د┘ç ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `is_installment` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘è ╪╣┘┘ë ╪ث┘é╪│╪د╪╖',
  `installment_plan` text COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘╪ث┘é╪│╪د╪╖',
  `discount_percentage` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪«╪╡┘à',
  `discount_reason` text COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪«╪╡┘à',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `printed_count` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪▒╪د╪ز ╪╖╪ذ╪د╪╣╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `first_printed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ث┘ê┘ ╪╖╪ذ╪د╪╣╪ر',
  `is_locked` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à┘é┘┘╪ر ╪ذ╪╣╪» ╪د┘╪╖╪ذ╪د╪╣╪ر',
  `treatment_plan_id` int DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_inv_20261108_131321`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_inv_20261108_131321` (
  `id` int NOT NULL DEFAULT '0',
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `doctor_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ/╪د┘┘à╪╣╪د┘╪ش (╪╖╪ذ┘è╪ذ╪î ┘┘┘è╪î ┘à┘à╪▒╪╢) ┘à┘ ╪ش╪»┘ê┘ ╪د┘┘à┘ê╪╕┘┘è┘',
  `invoice_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `due_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `subtotal` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ش┘à┘ê╪╣ ╪د┘╪ش╪▓╪خ┘è',
  `tax_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╢╪▒┘è╪ذ╪ر',
  `discount_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪«╪╡┘à',
  `total_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `paid_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `remaining_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è',
  `is_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪د┘╪»┘╪╣ ╪ذ╪د┘┘â╪د┘à┘',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `status` enum('DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'DRAFT' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `direction` enum('INCOMING') COLLATE utf8mb4_general_ci DEFAULT 'INCOMING' COMMENT '╪د╪ز╪ش╪د┘ç ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `is_installment` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘è ╪╣┘┘ë ╪ث┘é╪│╪د╪╖',
  `installment_plan` text COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘╪ث┘é╪│╪د╪╖',
  `discount_percentage` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪«╪╡┘à',
  `discount_reason` text COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪«╪╡┘à',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `printed_count` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪▒╪د╪ز ╪╖╪ذ╪د╪╣╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `first_printed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ث┘ê┘ ╪╖╪ذ╪د╪╣╪ر',
  `is_locked` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à┘é┘┘╪ر ╪ذ╪╣╪» ╪د┘╪╖╪ذ╪د╪╣╪ر',
  `treatment_plan_id` int DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_inv_20261108_131544`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_inv_20261108_131544` (
  `id` int NOT NULL DEFAULT '0',
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `doctor_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ/╪د┘┘à╪╣╪د┘╪ش (╪╖╪ذ┘è╪ذ╪î ┘┘┘è╪î ┘à┘à╪▒╪╢) ┘à┘ ╪ش╪»┘ê┘ ╪د┘┘à┘ê╪╕┘┘è┘',
  `invoice_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `due_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `subtotal` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ش┘à┘ê╪╣ ╪د┘╪ش╪▓╪خ┘è',
  `tax_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╢╪▒┘è╪ذ╪ر',
  `discount_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪«╪╡┘à',
  `total_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `paid_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `remaining_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è',
  `is_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪د┘╪»┘╪╣ ╪ذ╪د┘┘â╪د┘à┘',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `status` enum('DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'DRAFT' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `direction` enum('INCOMING') COLLATE utf8mb4_general_ci DEFAULT 'INCOMING' COMMENT '╪د╪ز╪ش╪د┘ç ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `is_installment` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘è ╪╣┘┘ë ╪ث┘é╪│╪د╪╖',
  `installment_plan` text COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘╪ث┘é╪│╪د╪╖',
  `discount_percentage` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪«╪╡┘à',
  `discount_reason` text COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪«╪╡┘à',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `printed_count` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪▒╪د╪ز ╪╖╪ذ╪د╪╣╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `first_printed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ث┘ê┘ ╪╖╪ذ╪د╪╣╪ر',
  `is_locked` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à┘é┘┘╪ر ╪ذ╪╣╪» ╪د┘╪╖╪ذ╪د╪╣╪ر',
  `treatment_plan_id` int DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_inv_20261108_132641`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_inv_20261108_132641` (
  `id` int NOT NULL DEFAULT '0',
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `doctor_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ/╪د┘┘à╪╣╪د┘╪ش (╪╖╪ذ┘è╪ذ╪î ┘┘┘è╪î ┘à┘à╪▒╪╢) ┘à┘ ╪ش╪»┘ê┘ ╪د┘┘à┘ê╪╕┘┘è┘',
  `invoice_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `due_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `subtotal` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ش┘à┘ê╪╣ ╪د┘╪ش╪▓╪خ┘è',
  `tax_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╢╪▒┘è╪ذ╪ر',
  `discount_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪«╪╡┘à',
  `total_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `paid_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `remaining_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è',
  `is_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪د┘╪»┘╪╣ ╪ذ╪د┘┘â╪د┘à┘',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `status` enum('DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'DRAFT' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `direction` enum('INCOMING') COLLATE utf8mb4_general_ci DEFAULT 'INCOMING' COMMENT '╪د╪ز╪ش╪د┘ç ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `is_installment` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘è ╪╣┘┘ë ╪ث┘é╪│╪د╪╖',
  `installment_plan` text COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘╪ث┘é╪│╪د╪╖',
  `discount_percentage` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪«╪╡┘à',
  `discount_reason` text COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪«╪╡┘à',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `printed_count` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪▒╪د╪ز ╪╖╪ذ╪د╪╣╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `first_printed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ث┘ê┘ ╪╖╪ذ╪د╪╣╪ر',
  `is_locked` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à┘é┘┘╪ر ╪ذ╪╣╪» ╪د┘╪╖╪ذ╪د╪╣╪ر',
  `treatment_plan_id` int DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_inv_20261108_140314`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_inv_20261108_140314` (
  `id` int NOT NULL DEFAULT '0',
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `doctor_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ/╪د┘┘à╪╣╪د┘╪ش (╪╖╪ذ┘è╪ذ╪î ┘┘┘è╪î ┘à┘à╪▒╪╢) ┘à┘ ╪ش╪»┘ê┘ ╪د┘┘à┘ê╪╕┘┘è┘',
  `invoice_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `due_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `subtotal` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ش┘à┘ê╪╣ ╪د┘╪ش╪▓╪خ┘è',
  `tax_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╢╪▒┘è╪ذ╪ر',
  `discount_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪«╪╡┘à',
  `total_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `paid_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `remaining_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è',
  `is_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪د┘╪»┘╪╣ ╪ذ╪د┘┘â╪د┘à┘',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `status` enum('DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'DRAFT' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `direction` enum('INCOMING') COLLATE utf8mb4_general_ci DEFAULT 'INCOMING' COMMENT '╪د╪ز╪ش╪د┘ç ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `is_installment` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘è ╪╣┘┘ë ╪ث┘é╪│╪د╪╖',
  `installment_plan` text COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘╪ث┘é╪│╪د╪╖',
  `discount_percentage` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪«╪╡┘à',
  `discount_reason` text COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪«╪╡┘à',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `printed_count` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪▒╪د╪ز ╪╖╪ذ╪د╪╣╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `first_printed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ث┘ê┘ ╪╖╪ذ╪د╪╣╪ر',
  `is_locked` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à┘é┘┘╪ر ╪ذ╪╣╪» ╪د┘╪╖╪ذ╪د╪╣╪ر',
  `treatment_plan_id` int DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_rcp_20261108_122552`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_rcp_20261108_122552` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_rcp_20261108_122803`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_rcp_20261108_122803` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_rcp_20261108_123558`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_rcp_20261108_123558` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_rcp_20261108_130625`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_rcp_20261108_130625` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_rcp_20261108_130845`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_rcp_20261108_130845` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_rcp_20261108_131055`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_rcp_20261108_131055` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_rcp_20261108_131315`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_rcp_20261108_131315` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_rcp_20261108_131834`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_rcp_20261108_131834` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_rcp_20261108_133150`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_rcp_20261108_133150` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_ref_20261108_131244`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_ref_20261108_131244` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_ref_20261108_131502`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_ref_20261108_131502` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `backup_renum_ref_20261108_132552`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `backup_renum_ref_20261108_132552` (
  `id` int NOT NULL DEFAULT '0',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `billable_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `billable_items` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `invoice_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `source_type` enum('VISIT_PROCEDURE','LAB_REQUEST','PRESCRIPTION','IMAGING') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à╪╡╪»╪▒',
  `source_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪╡╪»╪▒',
  `quantity` int NOT NULL DEFAULT '1' COMMENT '╪د┘┘â┘à┘è╪ر',
  `unit_price` decimal(12,4) NOT NULL COMMENT '╪│╪╣╪▒ ╪د┘┘ê╪ص╪»╪ر',
  `total_price` decimal(12,4) NOT NULL COMMENT '╪د┘╪│╪╣╪▒ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `discount_amount` decimal(12,4) DEFAULT '0.0000' COMMENT '┘é┘è┘à╪ر ╪د┘╪«╪╡┘à',
  `final_price` decimal(12,4) NOT NULL COMMENT '╪د┘╪│╪╣╪▒ ╪د┘┘┘ç╪د╪خ┘è',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_invoice_source` (`invoice_id`,`source_type`,`source_id`),
  KEY `fk_billable_items_invoice` (`invoice_id`),
  KEY `idx_source` (`source_type`,`source_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `booking_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_sessions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `chat_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `patient_id` int DEFAULT NULL,
  `step` varchar(50) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'START',
  `data` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_chat` (`chat_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `branches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `branches` (
  `id` int NOT NULL AUTO_INCREMENT,
  `branch_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `branch_name_ar` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `address` text COLLATE utf8mb4_general_ci,
  `phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `calendar_event_mapping`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `calendar_event_mapping` (
  `id` int NOT NULL AUTO_INCREMENT,
  `appointment_id` int NOT NULL,
  `google_event_id` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `synced_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `appointment_id` (`appointment_id`),
  KEY `google_event_id` (`google_event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `cash_closing_lines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cash_closing_lines` (
  `id` int NOT NULL AUTO_INCREMENT,
  `closing_id` int NOT NULL,
  `direction` enum('IN','OUT') COLLATE utf8mb4_general_ci NOT NULL,
  `currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD',
  `payment_method` varchar(50) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH',
  `expected_amount` decimal(14,4) NOT NULL DEFAULT '0.0000',
  `counted_amount` decimal(14,4) DEFAULT NULL,
  `variance` decimal(14,4) NOT NULL DEFAULT '0.0000',
  `notes` text COLLATE utf8mb4_general_ci,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cash_closing_line` (`closing_id`,`direction`,`currency`,`payment_method`),
  KEY `idx_cash_closing_line_closing` (`closing_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `cash_closings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cash_closings` (
  `id` int NOT NULL AUTO_INCREMENT,
  `closing_date` date NOT NULL,
  `status` enum('DRAFT','REVIEWED','CLOSED','REOPENED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'DRAFT',
  `opening_balance` decimal(14,4) NOT NULL DEFAULT '0.0000',
  `expected_in` decimal(14,4) NOT NULL DEFAULT '0.0000',
  `expected_out` decimal(14,4) NOT NULL DEFAULT '0.0000',
  `expected_net` decimal(14,4) NOT NULL DEFAULT '0.0000',
  `counted_total` decimal(14,4) NOT NULL DEFAULT '0.0000',
  `variance` decimal(14,4) NOT NULL DEFAULT '0.0000',
  `closing_balance` decimal(14,4) NOT NULL DEFAULT '0.0000',
  `discrepancy_reason` text COLLATE utf8mb4_general_ci,
  `notes` text COLLATE utf8mb4_general_ci,
  `attachment_path` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `reviewed_by` int DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `closed_by` int DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `reopened_by` int DEFAULT NULL,
  `reopened_at` datetime DEFAULT NULL,
  `reopen_reason` text COLLATE utf8mb4_general_ci,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cash_closing_date` (`closing_date`),
  KEY `idx_cash_closing_status` (`status`),
  KEY `idx_cash_closing_closed` (`closed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `conversation_participants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conversation_participants` (
  `id` int NOT NULL AUTO_INCREMENT,
  `conversation_id` int NOT NULL,
  `user_id` int NOT NULL,
  `is_admin` tinyint NOT NULL DEFAULT '0',
  `joined_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `left_at` timestamp NULL DEFAULT NULL,
  `last_read_message_id` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_conversation_user` (`conversation_id`,`user_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=492 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `conversations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conversations` (
  `id` int NOT NULL AUTO_INCREMENT,
  `title` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `type` enum('direct','group','system') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'direct',
  `status` enum('active','archived','blocked') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int NOT NULL,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_type` (`type`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=242 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `cost_centers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cost_centers` (
  `id` int NOT NULL AUTO_INCREMENT,
  `code` varchar(30) COLLATE utf8mb4_general_ci NOT NULL,
  `name_ar` varchar(120) COLLATE utf8mb4_general_ci NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `currencies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `currencies` (
  `id` int NOT NULL AUTO_INCREMENT,
  `currency_code` varchar(3) COLLATE utf8mb4_general_ci NOT NULL,
  `currency_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `currency_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `currency_symbol` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `symbol_position` enum('BEFORE','AFTER') COLLATE utf8mb4_general_ci DEFAULT 'BEFORE',
  `decimal_places` int DEFAULT '2',
  `is_active` tinyint(1) DEFAULT '1',
  `is_primary` tinyint(1) DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `currency_code` (`currency_code`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `currency_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `currency_settings` (
  `id` int NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `setting_value` text COLLATE utf8mb4_general_ci,
  `description` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB AUTO_INCREMENT=45 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `customer_followup_messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_followup_messages` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `followup_id` int unsigned NOT NULL,
  `contact_date` datetime NOT NULL,
  `channel` varchar(20) COLLATE utf8mb4_general_ci DEFAULT 'PHONE',
  `notes` text COLLATE utf8mb4_general_ci,
  `result` text COLLATE utf8mb4_general_ci,
  `next_contact_date` datetime DEFAULT NULL,
  `created_by` int unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` int unsigned DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `deleted_by` int unsigned DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_followup` (`followup_id`),
  KEY `idx_contact_date` (`contact_date`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `customer_followups`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_followups` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `followup_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `patient_id` int NOT NULL,
  `category` enum('RECEIVABLE','APPOINTMENT','POST_TREATMENT','GENERAL') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'GENERAL',
  `subject` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `description` text COLLATE utf8mb4_general_ci,
  `followup_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `priority` enum('LOW','MEDIUM','HIGH','URGENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'MEDIUM',
  `method` enum('PHONE','WHATSAPP','SMS','EMAIL','VISIT','OTHER') COLLATE utf8mb4_general_ci DEFAULT 'PHONE',
  `related_receivable_id` int DEFAULT NULL,
  `related_appointment_id` int DEFAULT NULL,
  `related_visit_id` int DEFAULT NULL,
  `status` enum('OPEN','IN_PROGRESS','DONE','CLOSED','CANCELLED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'OPEN',
  `outcome_notes` text COLLATE utf8mb4_general_ci,
  `assigned_to` int DEFAULT NULL,
  `created_by` int unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` int unsigned DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `deleted_by` int unsigned DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_followup_number` (`followup_number`),
  KEY `idx_patient` (`patient_id`),
  KEY `idx_category` (`category`),
  KEY `idx_status` (`status`),
  KEY `idx_followup_date` (`followup_date`),
  KEY `idx_assigned` (`assigned_to`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `dental_lab_request_meta`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `dental_lab_request_meta` (
  `id` int NOT NULL AUTO_INCREMENT,
  `lab_request_id` int NOT NULL,
  `execution_type` enum('INTERNAL','EXTERNAL') COLLATE utf8mb4_unicode_ci DEFAULT 'EXTERNAL',
  `internal_stage` enum('DESIGN','PRINTING','PREPARING','COMPLETED') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `external_sent_files` text COLLATE utf8mb4_unicode_ci,
  `evaluation_rating` tinyint DEFAULT NULL,
  `evaluation_notes` text COLLATE utf8mb4_unicode_ci,
  `evaluated_by` int DEFAULT NULL,
  `evaluated_at` datetime DEFAULT NULL,
  `notified_at` datetime DEFAULT NULL,
  `notification_recipients` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_lab_request_id` (`lab_request_id`),
  KEY `idx_execution_type` (`execution_type`),
  KEY `idx_evaluation_rating` (`evaluation_rating`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `departments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `departments` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `department_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘é╪│┘à',
  `department_type` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `parent_id` int DEFAULT NULL,
  `parent_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `department_icon` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪ث┘è┘é┘ê┘╪ر ╪د┘┘é╪│┘à (Bootstrap Icons)',
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘',
  `phone_extension` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪ز╪ص┘ê┘è┘╪ر',
  `location` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à┘ê┘é╪╣ ╪»╪د╪«┘ ╪د┘╪╣┘è╪د╪»╪ر',
  `color_code` varchar(7) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘â┘ê╪» ╪د┘┘┘ê┘ ┘┘╪ز┘à┘è┘è╪▓',
  `appointment_duration` int DEFAULT NULL COMMENT '┘à╪»╪ر ╪د┘┘à┘ê╪╣╪» ╪د┘╪د┘╪ز╪▒╪د╪╢┘è╪ر',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `is_dental` tinyint(1) DEFAULT '0',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `devices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `devices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `device_code` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `device_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪ش┘ç╪د╪▓',
  `device_name_en` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `device_ip` varchar(45) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪╣┘┘ê╪د┘ IP ┘┘╪ش┘ç╪د╪▓',
  `device_port` int DEFAULT '4370' COMMENT '┘à┘┘╪░ ╪د┘╪د╪ز╪╡╪د┘',
  `device_model` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à┘ê╪»┘è┘ ╪د┘╪ش┘ç╪د╪▓',
  `serial_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪▒┘é┘à ╪د┘╪ز╪│┘╪│┘┘è',
  `branch_id` int DEFAULT NULL,
  `branch_name` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `location` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à┘ê┘é╪╣ ╪د┘╪ش┘ç╪د╪▓',
  `location_ar` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `location_en` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `status` enum('active','inactive','maintenance') COLLATE utf8mb4_general_ci DEFAULT 'active' COMMENT '╪ص╪د┘╪ر ╪د┘╪ش┘ç╪د╪▓',
  `is_online` tinyint(1) DEFAULT '0',
  `last_sync` datetime DEFAULT NULL COMMENT '╪ت╪«╪▒ ┘à╪▓╪د┘à┘╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `description` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `device_ip` (`device_ip`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `diagnoses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `diagnoses` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘╪ز╪┤╪«┘è╪╡',
  `diagnosis_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘╪ز╪┤╪«┘è╪╡ (ICD etc)',
  `diagnosis_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪ز╪┤╪«┘è╪╡ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `diagnosis_name_ar` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪ز╪┤╪«┘è╪╡ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `category` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪ز╪╡┘┘è┘ ╪د┘╪ز╪┤╪«┘è╪╡',
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `is_chronic` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘ê ┘à╪▒╪╢ ┘à╪▓┘à┘',
  `requires_followup` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘è╪ز╪╖┘╪ذ ┘à╪ز╪د╪ذ╪╣╪ر',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `diagnosis_code` (`diagnosis_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `disbursement_approvals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `disbursement_approvals` (
  `id` int NOT NULL AUTO_INCREMENT,
  `disbursement_id` int NOT NULL,
  `level` enum('ACCOUNTANT','GENERAL_MANAGER') COLLATE utf8mb4_general_ci NOT NULL,
  `action` enum('PENDING','APPROVED','REJECTED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PENDING',
  `user_id` int DEFAULT NULL,
  `note` text COLLATE utf8mb4_general_ci,
  `acted_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_disb_approval` (`disbursement_id`,`level`),
  KEY `idx_disb_appr_action` (`action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `disbursements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `disbursements` (
  `id` int NOT NULL AUTO_INCREMENT,
  `voucher_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `voucher_type` enum('OPERATING_EXPENSE','SUPPLIER_PAYMENT','PATIENT_REFUND','INVOICE_SURPLUS','SALARY_PAYMENT') COLLATE utf8mb4_general_ci NOT NULL,
  `source_table` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `source_id` int DEFAULT NULL,
  `patient_id` int DEFAULT NULL,
  `supplier_id` int DEFAULT NULL,
  `employee_id` int DEFAULT NULL,
  `invoice_id` int DEFAULT NULL,
  `expense_category_id` int DEFAULT NULL,
  `cost_center_id` int DEFAULT NULL,
  `beneficiary` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `amount` decimal(12,4) NOT NULL,
  `currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD',
  `exchange_rate` decimal(12,6) NOT NULL DEFAULT '1.000000',
  `amount_in_base_currency` decimal(12,4) NOT NULL,
  `payment_method` varchar(50) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH',
  `voucher_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `description` text COLLATE utf8mb4_general_ci,
  `notes` text COLLATE utf8mb4_general_ci,
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `attachment_path` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `status` enum('DRAFT','PENDING_APPROVAL','APPROVED','REJECTED','PAID','REVERSED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'DRAFT',
  `requested_by` int DEFAULT NULL,
  `approved_by` int DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `gm_approved_by` int DEFAULT NULL,
  `gm_approved_at` datetime DEFAULT NULL,
  `paid_by` int DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `reversal_of_id` int DEFAULT NULL,
  `reversing_voucher_id` int DEFAULT NULL,
  `reversed_by` int DEFAULT NULL,
  `reversed_at` datetime DEFAULT NULL,
  `legacy_table` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `legacy_id` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_disbursement_number` (`voucher_number`),
  KEY `idx_disb_type` (`voucher_type`),
  KEY `idx_disb_status` (`status`),
  KEY `idx_disb_date` (`voucher_date`),
  KEY `idx_disb_source` (`source_table`,`source_id`),
  KEY `idx_disb_legacy` (`legacy_table`,`legacy_id`),
  KEY `idx_disb_reversal` (`reversal_of_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `doctor_notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `doctor_notifications` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `appointment_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪╣╪» ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `notification_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘╪ح╪┤╪╣╪د╪▒',
  `title` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪╣┘┘ê╪د┘',
  `message` text COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘╪╡ ╪د┘╪▒╪│╪د┘╪ر',
  `is_read` tinyint(1) DEFAULT '0' COMMENT '╪ص╪د┘╪ر ╪د┘┘é╪▒╪د╪ة╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `read_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘é╪▒╪د╪ة╪ر',
  `additional_data` varchar(250) COLLATE utf8mb4_general_ci DEFAULT '0' COMMENT '╪ذ┘è╪د┘╪د╪ز ╪ح╪╢╪د┘┘è╪ر',
  PRIMARY KEY (`id`),
  KEY `idx_doctor_id` (`doctor_id`),
  KEY `idx_is_read` (`is_read`)
) ENGINE=InnoDB AUTO_INCREMENT=149 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `doctor_revenues`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `doctor_revenues` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `revenue_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘è╪▒╪د╪»',
  `source_type` enum('VISIT','PROCEDURE','INVOICE','INVOICE_CANCELLED') COLLATE utf8mb4_general_ci NOT NULL,
  `source_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪╡╪»╪▒',
  `procedure_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `service_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪«╪»┘à╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `total_amount` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `collected_amount` decimal(12,2) DEFAULT '0.00' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص╪╡┘',
  `commission_rate` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪╣┘à┘ê┘╪ر ╪د┘┘à╪╖╪ذ┘é╪ر',
  `commission_amount` decimal(12,2) DEFAULT '0.00' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╣┘à┘ê┘╪ر',
  `is_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪»┘╪╣ ╪د┘╪╣┘à┘ê┘╪ر',
  `paid_in_salary_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪│╪ش┘ ╪د┘╪▒╪د╪ز╪ذ ╪د┘╪░┘è ╪»┘╪╣ ┘┘è┘ç',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `doctor_id` (`doctor_id`),
  KEY `revenue_date` (`revenue_date`),
  KEY `source_type` (`source_type`,`source_id`),
  KEY `patient_id` (`patient_id`),
  KEY `paid_in_salary_id` (`paid_in_salary_id`),
  KEY `idx_service_id` (`service_id`),
  KEY `idx_procedure_id` (`procedure_id`),
  KEY `idx_source_id` (`source_id`),
  KEY `idx_dr_doc_date` (`doctor_id`,`revenue_date`)
) ENGINE=InnoDB AUTO_INCREMENT=9782 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `doctor_working_hours`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `doctor_working_hours` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `day_of_week` enum('SATURDAY','SUNDAY','MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘è┘ê┘à ╪د┘╪ث╪│╪ذ┘ê╪╣',
  `start_time` time NOT NULL DEFAULT '09:00:00' COMMENT '┘ê┘é╪ز ╪د┘╪ذ╪»╪د┘è╪ر',
  `end_time` time NOT NULL DEFAULT '17:00:00' COMMENT '┘ê┘é╪ز ╪د┘┘┘ç╪د┘è╪ر',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `max_appointments_per_day` int DEFAULT '20' COMMENT '╪د┘╪ص╪» ╪د┘╪ث┘é╪╡┘ë ┘┘┘à┘ê╪د╪╣┘è╪»',
  `appointment_interval` int DEFAULT '15' COMMENT '╪د┘┘╪د╪╡┘ ╪د┘╪▓┘à┘┘è ╪ذ┘è┘ ╪د┘┘à┘ê╪د╪╣┘è╪»',
  `break_start` time DEFAULT NULL COMMENT '╪ذ╪»╪د┘è╪ر ╪د┘╪د╪│╪ز╪▒╪د╪ص╪ر',
  `break_end` time DEFAULT NULL COMMENT '┘┘ç╪د┘è╪ر ╪د┘╪د╪│╪ز╪▒╪د╪ص╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_doctor_day` (`doctor_id`,`day_of_week`)
) ENGINE=InnoDB AUTO_INCREMENT=1128 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_allowances`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_allowances` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `contract_id` int DEFAULT NULL COMMENT '╪د┘╪╣┘é╪» ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `allowance_type` enum('housing','transportation','meals','education','health','other') COLLATE utf8mb4_general_ci NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `currency` varchar(3) COLLATE utf8mb4_general_ci DEFAULT 'USD',
  `effective_from` date NOT NULL,
  `effective_to` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `contract_id` (`contract_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_attendance_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_attendance_settings` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `default_shift_id` int DEFAULT NULL COMMENT '╪د┘┘ê╪▒╪»┘è╪ر ╪د┘╪د┘╪ز╪▒╪د╪╢┘è╪ر',
  `late_grace_minutes` int DEFAULT NULL COMMENT '┘à┘ç┘╪ر ╪د┘╪ز╪ث╪«┘è╪▒ ╪د┘┘à╪│┘à┘ê╪ص╪ر (╪»┘é╪د╪خ┘é)',
  `early_leave_grace_minutes` int DEFAULT NULL COMMENT '┘à┘ç┘╪ر ╪د┘╪«╪▒┘ê╪ش ╪د┘┘à╪ذ┘â╪▒ ╪د┘┘à╪│┘à┘ê╪ص╪ر (╪»┘é╪د╪خ┘é)',
  `auto_approve_overtime` tinyint(1) DEFAULT '0' COMMENT '╪د╪╣╪ز┘à╪د╪» ╪د┘╪│╪د╪╣╪د╪ز ╪د┘╪ح╪╢╪د┘┘è╪ر ╪ز┘┘é╪د╪خ┘è╪د┘ï',
  `max_overtime_per_day` decimal(5,2) DEFAULT NULL COMMENT '╪د┘╪ص╪» ╪د┘╪ث┘é╪╡┘ë ┘┘╪│╪د╪╣╪د╪ز ╪د┘╪ح╪╢╪د┘┘è╪ر ┘è┘ê┘à┘è╪د┘ï',
  `require_break` tinyint(1) DEFAULT '1' COMMENT '┘è╪ز╪╖┘╪ذ ╪د╪│╪ز╪▒╪د╪ص╪ر',
  `break_duration` int DEFAULT NULL COMMENT '┘à╪»╪ر ╪د┘╪د╪│╪ز╪▒╪د╪ص╪ر ╪ذ╪د┘╪»┘é╪د╪خ┘é',
  `effective_from` date NOT NULL,
  `effective_to` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `monthly_working_hours` decimal(5,2) DEFAULT '160.00' COMMENT '╪╣╪»╪» ╪│╪د╪╣╪د╪ز ╪د┘╪╣┘à┘ ╪د┘╪┤┘ç╪▒┘è╪ر ╪د┘╪╣╪╕┘à┘ë',
  `overtime_rate` decimal(3,2) DEFAULT '1.50' COMMENT '┘à╪╣╪د┘à┘ ╪د┘╪│╪د╪╣╪د╪ز ╪د┘╪ح╪╢╪د┘┘è╪ر',
  `overtime_hourly_rate` decimal(8,2) DEFAULT NULL COMMENT '╪ث╪ش╪▒ ╪د┘╪│╪د╪╣╪ر ╪د┘╪ح╪╢╪د┘┘è╪ر',
  `late_penalty_per_hour` decimal(10,2) DEFAULT '0.00' COMMENT '╪╣┘é┘ê╪ذ╪ر ╪د┘╪ز╪ث╪«┘è╪▒ ┘┘â┘ ╪│╪د╪╣╪ر',
  `monthly_permission_hours` decimal(5,2) DEFAULT '0.00' COMMENT '╪د┘╪ح╪░┘ê┘╪د╪ز ╪د┘╪│╪د╪╣┘è╪ر ╪د┘┘à╪│┘à┘ê╪ص╪ر ╪┤┘ç╪▒┘è╪د┘ï',
  `enable_attendance_tracking` tinyint(1) DEFAULT '0' COMMENT '╪ز┘╪╣┘è┘ ╪ز╪ز╪ذ╪╣ ╪د┘╪ص╪╢┘ê╪▒',
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `default_shift_id` (`default_shift_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_bonuses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_bonuses` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `bonus_type` enum('performance','holiday','attendance','special','other') COLLATE utf8mb4_general_ci NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `currency` varchar(3) COLLATE utf8mb4_general_ci DEFAULT 'USD',
  `bonus_date` date NOT NULL,
  `reason` text COLLATE utf8mb4_general_ci,
  `approved_by` int DEFAULT NULL,
  `status` enum('pending','approved','paid','cancelled') COLLATE utf8mb4_general_ci DEFAULT 'pending',
  `paid_in_payroll_id` int DEFAULT NULL COMMENT '╪ز┘à ╪╡╪▒┘┘ç╪د ┘┘è ╪▒╪د╪ز╪ذ ╪د┘╪┤┘ç╪▒',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `approved_by` (`approved_by`),
  KEY `paid_in_payroll_id` (`paid_in_payroll_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_contracts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_contracts` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `contract_code` varchar(20) COLLATE utf8mb4_general_ci NOT NULL,
  `contract_type` enum('monthly','hourly') COLLATE utf8mb4_general_ci NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date DEFAULT NULL,
  `is_current` tinyint(1) DEFAULT '1',
  `monthly_salary` decimal(10,2) DEFAULT '0.00',
  `hourly_rate` decimal(8,2) DEFAULT '0.00',
  `overtime_rate_hourly` decimal(8,2) DEFAULT NULL,
  `weekly_hours_cap` int DEFAULT '40',
  `monthly_hours_cap` int DEFAULT '160',
  `allowances` decimal(10,2) DEFAULT '0.00',
  `transportation` decimal(8,2) DEFAULT '0.00',
  `housing` decimal(8,2) DEFAULT '0.00',
  `other_benefits` decimal(10,2) DEFAULT '0.00',
  `currency` varchar(3) COLLATE utf8mb4_general_ci DEFAULT 'USD',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `contract_code` (`contract_code`),
  KEY `employee_id` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_deductions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_deductions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `deduction_type` enum('loan','advance','absence','late','penalty','insurance','tax','other') COLLATE utf8mb4_general_ci NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `deduction_date` date NOT NULL,
  `reason` text COLLATE utf8mb4_general_ci,
  `reference` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `status` enum('pending','approved','rejected','paid') COLLATE utf8mb4_general_ci DEFAULT 'pending',
  `approved_by` int DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `rejection_reason` text COLLATE utf8mb4_general_ci,
  `paid_at` datetime DEFAULT NULL,
  `created_by` int NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `idx_status` (`status`),
  KEY `idx_date` (`deduction_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_departments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_departments` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `department_id` int NOT NULL,
  `payment_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'FIXED',
  `base_salary` decimal(12,2) DEFAULT '0.00',
  `hourly_rate` decimal(10,2) DEFAULT '0.00',
  `commission_rate` decimal(5,2) DEFAULT '0.00',
  `commission_type` enum('REVENUE','PROFIT','COLLECTED','PROCEDURE') COLLATE utf8mb4_general_ci DEFAULT 'COLLECTED',
  `target_specialties` decimal(12,2) DEFAULT '0.00',
  `salary` decimal(12,2) DEFAULT '0.00',
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_emp_dept` (`employee_id`,`department_id`)
) ENGINE=InnoDB AUTO_INCREMENT=261 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_leave_balance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_leave_balance` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `year` int NOT NULL,
  `leave_type` enum('annual','sick','emergency') COLLATE utf8mb4_general_ci NOT NULL,
  `total_days` decimal(5,2) DEFAULT '0.00' COMMENT '╪ح╪ش┘à╪د┘┘è ╪د┘╪ث┘è╪د┘à ╪د┘┘à┘à┘┘ê╪ص╪ر',
  `used_days` decimal(5,2) DEFAULT '0.00' COMMENT '╪د┘╪ث┘è╪د┘à ╪د┘┘à╪│╪ز╪«╪»┘à╪ر',
  `remaining_days` decimal(5,2) GENERATED ALWAYS AS ((`total_days` - `used_days`)) STORED,
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_employee_year_type` (`employee_id`,`year`,`leave_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_leave_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_leave_requests` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `leave_type` enum('annual','sick','emergency','maternity','unpaid','other') COLLATE utf8mb4_general_ci NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `total_days` int GENERATED ALWAYS AS (((to_days(`end_date`) - to_days(`start_date`)) + 1)) STORED,
  `reason` text COLLATE utf8mb4_general_ci,
  `status` enum('pending','approved','rejected','cancelled') COLLATE utf8mb4_general_ci DEFAULT 'pending',
  `approved_by` int DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `rejection_reason` text COLLATE utf8mb4_general_ci,
  `notes` text COLLATE utf8mb4_general_ci,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `approved_by` (`approved_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_loan_installments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_loan_installments` (
  `id` int NOT NULL AUTO_INCREMENT,
  `loan_id` int NOT NULL,
  `installment_number` int NOT NULL,
  `due_date` date NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `paid_date` date DEFAULT NULL,
  `paid_amount` decimal(10,2) DEFAULT '0.00',
  `status` enum('pending','paid','partial','overdue','cancelled') COLLATE utf8mb4_general_ci DEFAULT 'pending',
  `deducted_from_payroll_id` int DEFAULT NULL COMMENT '╪ز┘à ╪«╪╡┘à┘ç ┘à┘ ╪▒╪د╪ز╪ذ ╪د┘╪┤┘ç╪▒',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `loan_id` (`loan_id`),
  KEY `deducted_from_payroll_id` (`deducted_from_payroll_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_loans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_loans` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `loan_type` enum('salary_advance','personal_loan','emergency','other') COLLATE utf8mb4_general_ci NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `currency` varchar(3) COLLATE utf8mb4_general_ci DEFAULT 'USD',
  `request_date` date NOT NULL,
  `approval_date` date DEFAULT NULL,
  `installments_count` int DEFAULT '1' COMMENT '╪╣╪»╪» ╪د┘╪ث┘é╪│╪د╪╖',
  `installment_amount` decimal(10,2) DEFAULT NULL COMMENT '┘é┘è┘à╪ر ╪د┘┘é╪│╪╖ ╪د┘╪┤┘ç╪▒┘è',
  `paid_amount` decimal(12,2) DEFAULT '0.00' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ ╪ص╪ز┘ë ╪د┘╪ت┘',
  `remaining_amount` decimal(12,2) DEFAULT NULL,
  `reason` text COLLATE utf8mb4_general_ci,
  `status` enum('pending','approved','rejected','active','completed','defaulted') COLLATE utf8mb4_general_ci DEFAULT 'pending',
  `approved_by` int DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `rejected_by` int DEFAULT NULL,
  `rejection_reason` text COLLATE utf8mb4_general_ci,
  `notes` text COLLATE utf8mb4_general_ci,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `approved_by` (`approved_by`),
  KEY `rejected_by` (`rejected_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_permissions` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `employee_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪╕┘',
  `permission_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح╪░┘',
  `start_time` time DEFAULT NULL COMMENT '┘ê┘é╪ز ╪د┘╪ذ╪»╪د┘è╪ر',
  `end_time` time DEFAULT NULL COMMENT '┘ê┘é╪ز ╪د┘┘┘ç╪د┘è╪ر',
  `total_hours` decimal(5,2) NOT NULL DEFAULT '0.00' COMMENT '╪╣╪»╪» ╪│╪د╪╣╪د╪ز ╪د┘╪ح╪░┘',
  `reason` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪│╪ذ╪ذ ╪د┘╪ح╪░┘',
  `status` enum('PENDING','APPROVED','REJECTED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING' COMMENT '╪ص╪د┘╪ر ╪د┘╪ح╪░┘',
  `approved_by` int DEFAULT NULL COMMENT '┘à┘┘┘ْ ┘ê╪د┘┘é ╪╣┘┘ë ╪د┘╪ح╪░┘',
  `approved_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à┘ê╪د┘┘é╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_by` int DEFAULT NULL COMMENT '╪ز┘à ╪د┘╪ح┘╪┤╪د╪ة ╪ذ┘ê╪د╪│╪╖╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `permission_date` (`permission_date`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_salaries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_salaries` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `employee_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪╕┘',
  `salary_system_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ┘╪╕╪د┘à ╪د┘╪▒╪د╪ز╪ذ',
  `base_salary` decimal(12,2) DEFAULT '0.00' COMMENT '╪د┘╪▒╪د╪ز╪ذ ╪د┘╪ث╪│╪د╪│┘è',
  `hourly_rate` decimal(10,2) DEFAULT '0.00' COMMENT '╪د┘╪ث╪ش╪▒ ╪ذ╪د┘╪│╪د╪╣╪ر',
  `commission_rate` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪╣┘à┘ê┘╪ر (%)',
  `commission_type` enum('REVENUE','PROFIT','COLLECTED','PROCEDURE') COLLATE utf8mb4_general_ci DEFAULT 'REVENUE' COMMENT '┘┘ê╪╣ ╪د┘╪╣┘à┘ê┘╪ر',
  `performance_bonus` decimal(5,2) DEFAULT '0.00' COMMENT '┘à┘â╪د┘╪ث╪ر ╪د┘╪ث╪»╪د╪ة (%)',
  `target_revenue` decimal(12,2) DEFAULT '0.00' COMMENT '╪د┘┘ç╪»┘ ┘à┘ ╪د┘╪ح┘è╪▒╪د╪»╪د╪ز',
  `effective_from` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪│╪▒┘è╪د┘ ┘à┘',
  `effective_to` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪│╪▒┘è╪د┘ ╪ح┘┘ë',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `salary_system_id` (`salary_system_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_shift_overrides`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_shift_overrides` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `date` date NOT NULL,
  `shift_id` int NOT NULL,
  `reason` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_emp_date` (`employee_id`,`date`),
  KEY `shift_id` (`shift_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employee_shift_patterns`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_shift_patterns` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `day_of_week` tinyint NOT NULL COMMENT '0=Sunday, 1=Monday, ..., 6=Saturday',
  `shift_id` int NOT NULL,
  `effective_from` date NOT NULL,
  `effective_to` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_emp_day` (`employee_id`,`day_of_week`),
  KEY `shift_id` (`shift_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `employees`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employees` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘┘à┘ê╪╕┘',
  `employee_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪▒┘é┘à ╪د┘┘ê╪╕┘è┘┘è',
  `profile_photo` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `employee_code` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `device_user_id` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `device_id` int DEFAULT NULL,
  `user_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪ص╪│╪د╪ذ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `first_name` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘╪ث┘ê┘',
  `father_name` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ث╪ذ',
  `last_name` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪╣╪د╪خ┘╪ر',
  `full_name_ar` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `full_name_en` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `national_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘ç┘ê┘è╪ر ╪د┘┘ê╪╖┘┘è╪ر',
  `date_of_birth` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à┘è┘╪د╪»',
  `gender` enum('MALE','FEMALE') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ش┘╪│',
  `phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘ç╪د╪ز┘',
  `mobile` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪ص┘à┘ê┘',
  `telegram_chat_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ┘à╪ص╪د╪»╪س╪ر ╪ز┘┘è╪ش╪▒╪د┘à ┘┘╪ز╪░┘â┘è╪▒╪د╪ز',
  `email` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ذ╪▒┘è╪» ╪د┘╪ح┘┘â╪ز╪▒┘ê┘┘è',
  `address` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪╣┘┘ê╪د┘',
  `job_title` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪│┘à┘ë ╪د┘┘ê╪╕┘è┘┘è ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `job_title_ar` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪│┘à┘ë ╪د┘┘ê╪╕┘è┘┘è ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `department_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘é╪│┘à',
  `branch_id` int DEFAULT NULL,
  `employee_type` varchar(25) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à┘ê╪╕┘',
  `hire_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ز╪╣┘è┘è┘',
  `employment_type` enum('full_time','part_time','contract','temporary') COLLATE utf8mb4_general_ci DEFAULT 'full_time',
  `salary_type` enum('monthly','hourly') COLLATE utf8mb4_general_ci DEFAULT 'monthly',
  `monthly_salary` decimal(10,2) DEFAULT '0.00',
  `currency` varchar(3) COLLATE utf8mb4_general_ci DEFAULT 'USD',
  `payment_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘╪╕╪د┘à ╪د┘╪»┘╪╣ (╪▒╪د╪ز╪ذ/╪╣┘à┘ê┘╪ر)',
  `base_salary` int NOT NULL COMMENT '╪د┘╪▒╪د╪ز╪ذ ╪د┘╪ث╪│╪د╪│┘è',
  `commission_rate` int NOT NULL COMMENT '┘╪│╪ذ╪ر ╪د┘╪╣┘à┘ê┘╪ر',
  `target_specialties` int NOT NULL COMMENT '╪د┘╪ث┘ç╪»╪د┘ ╪د┘╪«╪د╪╡╪ر ╪ذ╪د┘╪ز╪«╪╡╪╡╪د╪ز',
  `salary` decimal(10,2) DEFAULT NULL COMMENT '╪د┘╪▒╪د╪ز╪ذ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `employment_status` enum('ACTIVE','INACTIVE','SUSPENDED') COLLATE utf8mb4_general_ci DEFAULT 'ACTIVE' COMMENT '╪ص╪د┘╪ر ╪د┘╪ز┘ê╪╕┘è┘',
  `medical_license_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪ز╪▒╪«┘è╪╡ ╪د┘╪╖╪ذ┘è',
  `specialization` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ز╪«╪╡╪╡ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `specialization_ar` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ز╪«╪╡╪╡ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `qualifications` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘à╪ج┘ç┘╪د╪ز ╪د┘╪╣┘┘à┘è╪ر',
  `shift_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ┘╪ز╪▒╪ر ╪د┘╪╣┘à┘',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL DEFAULT '0' COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `is_active` int NOT NULL DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `salary_system_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ┘╪╕╪د┘à ╪د┘╪▒╪د╪ز╪ذ',
  `hourly_rate` decimal(10,2) DEFAULT '0.00' COMMENT '╪د┘╪ث╪ش╪▒ ╪ذ╪د┘╪│╪د╪╣╪ر',
  `overtime_rate_hourly` decimal(8,2) DEFAULT NULL,
  `weekly_hours_cap` int DEFAULT '40',
  `monthly_hours_cap` int DEFAULT '160',
  `allowances` decimal(10,2) DEFAULT '0.00',
  `transportation` decimal(8,2) DEFAULT '0.00',
  `housing` decimal(8,2) DEFAULT '0.00',
  `other_benefits` decimal(10,2) DEFAULT '0.00',
  `status` enum('active','inactive','suspended','terminated') COLLATE utf8mb4_general_ci DEFAULT 'active',
  `overtime_rate` decimal(3,2) DEFAULT '1.50',
  `tax_rate` decimal(5,2) DEFAULT '0.00',
  `commission_type` enum('REVENUE','PROFIT','COLLECTED','PROCEDURE') COLLATE utf8mb4_general_ci DEFAULT 'COLLECTED' COMMENT '┘┘ê╪╣ ╪د┘╪╣┘à┘ê┘╪ر',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `employee_code` (`employee_code`),
  UNIQUE KEY `unique_device_user_per_device` (`device_user_id`,`device_id`),
  KEY `shift_id` (`shift_id`),
  KEY `department_id` (`department_id`),
  KEY `idx_payment_type` (`payment_type`),
  KEY `idx_salary_system` (`salary_system_id`),
  KEY `idx_commission_rate` (`commission_rate`),
  KEY `idx_hourly_rate` (`hourly_rate`),
  KEY `idx_employee_code` (`employee_code`),
  KEY `idx_device_user_id` (`device_user_id`),
  KEY `idx_status` (`status`),
  KEY `idx_salary_type` (`salary_type`),
  KEY `employees_ibfk_device` (`device_id`)
) ENGINE=InnoDB AUTO_INCREMENT=52 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `exchange_rates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `exchange_rates` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `base_currency` varchar(3) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر',
  `target_currency` varchar(3) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪╣┘à┘╪ر ╪د┘┘ç╪»┘',
  `exchange_rate` decimal(10,4) NOT NULL COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘',
  `effective_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪│╪▒┘è╪د┘',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=171 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `expense_approvals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `expense_approvals` (
  `id` int NOT NULL AUTO_INCREMENT,
  `parent_table` enum('operating_expenses','payments') COLLATE utf8mb4_general_ci NOT NULL,
  `parent_id` int NOT NULL,
  `level` enum('SUPERVISOR','ACCOUNTANT','GENERAL_MANAGER') COLLATE utf8mb4_general_ci NOT NULL,
  `user_id` int DEFAULT NULL,
  `action` enum('PENDING','APPROVED','REJECTED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PENDING',
  `note` text COLLATE utf8mb4_general_ci,
  `acted_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_approval` (`parent_table`,`parent_id`,`level`),
  KEY `idx_ea_parent` (`parent_table`,`parent_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `expense_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `expense_attachments` (
  `id` int NOT NULL AUTO_INCREMENT,
  `parent_table` enum('operating_expenses','payments') COLLATE utf8mb4_general_ci NOT NULL,
  `parent_id` int NOT NULL,
  `doc_type` enum('TAX_INVOICE','DISBURSEMENT_ORDER','RECEIPT_REPORT','CONTRACT','STATEMENT','BANK_SLIP','PAYROLL','AMORTIZATION','OTHER') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'OTHER',
  `file_path` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `original_name` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `uploaded_by` int DEFAULT NULL,
  `uploaded_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ea_parent` (`parent_table`,`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `expense_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `expense_categories` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `category_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘┘╪خ╪ر',
  `category_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘╪خ╪ر ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `category_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘╪خ╪ر ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `parent_id` int DEFAULT NULL COMMENT '╪د┘┘╪خ╪ر ╪د┘╪ث╪ذ',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `category_code` (`category_code`)
) ENGINE=InnoDB AUTO_INCREMENT=25 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `financial_monitor_findings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `financial_monitor_findings` (
  `id` int NOT NULL AUTO_INCREMENT,
  `finding_key` varchar(191) COLLATE utf8mb4_general_ci NOT NULL,
  `rule_key` varchar(80) COLLATE utf8mb4_general_ci NOT NULL,
  `severity` enum('INFO','WARN','HIGH','CRITICAL') COLLATE utf8mb4_general_ci NOT NULL,
  `entity_type` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `entity_id` int DEFAULT NULL,
  `title` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `expected` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `actual` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `diff_amount` decimal(14,4) DEFAULT NULL,
  `details_json` text COLLATE utf8mb4_general_ci,
  `ref_url` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `baseline` tinyint(1) NOT NULL DEFAULT '0',
  `status` enum('OPEN','ACK','RESOLVED','IGNORED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'OPEN',
  `first_seen_at` datetime NOT NULL,
  `last_seen_at` datetime NOT NULL,
  `last_run_id` int DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `resolved_by` int DEFAULT NULL,
  `resolution_note` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_finding_key` (`finding_key`),
  KEY `idx_fmf_status` (`status`),
  KEY `idx_fmf_severity` (`severity`),
  KEY `idx_fmf_rule` (`rule_key`),
  KEY `idx_fmf_baseline` (`baseline`),
  KEY `idx_fmf_entity` (`entity_type`,`entity_id`)
) ENGINE=InnoDB AUTO_INCREMENT=34 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `financial_monitor_runs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `financial_monitor_runs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `run_type` enum('FULL','QUICK','MANUAL') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'FULL',
  `started_at` datetime NOT NULL,
  `finished_at` datetime DEFAULT NULL,
  `status` enum('RUNNING','COMPLETED','FAILED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'RUNNING',
  `findings_count` int NOT NULL DEFAULT '0',
  `critical_count` int NOT NULL DEFAULT '0',
  `summary_json` text COLLATE utf8mb4_general_ci,
  `triggered_by` int DEFAULT NULL,
  `notified_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fmr_started` (`started_at`),
  KEY `idx_fmr_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `followup_notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `followup_notifications` (
  `id` int NOT NULL AUTO_INCREMENT,
  `procedure_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `appointment_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪╣╪» ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `notification_type` enum('FOLLOWUP_REMINDER','APPOINTMENT_REMINDER','DAILY_DIGEST') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘╪ح╪┤╪╣╪د╪▒',
  `message` text COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘╪╡ ╪د┘╪▒╪│╪د┘╪ر',
  `recipient_phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘ç╪د╪ز┘ ╪د┘┘à╪│╪ز┘┘à',
  `status` enum('PENDING','SENT','FAILED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING' COMMENT '╪ص╪د┘╪ر ╪د┘╪ح╪▒╪│╪د┘',
  `sent_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح╪▒╪│╪د┘',
  `error_message` text COLLATE utf8mb4_general_ci COMMENT '╪▒╪│╪د┘╪ر ╪د┘╪«╪╖╪ث ╪ح┘ ┘ê╪ش╪»╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `procedure_id` (`procedure_id`),
  KEY `appointment_id` (`appointment_id`),
  KEY `patient_id` (`patient_id`),
  KEY `status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `imaging`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `imaging` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `imaging_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ز╪╡┘ê┘è╪▒',
  `procedure_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ح╪ش╪▒╪د╪ة ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `prescription_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘ê╪╡┘╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `imaging_type` enum('X_RAY','CT_SCAN','MRI','ULTRASOUND','PANORAMIC','CBCT','OTHER') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘╪ز╪╡┘ê┘è╪▒',
  `body_part` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ش╪▓╪ة ╪د┘┘à╪╡┘ê╪▒',
  `tooth_numbers` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪ث╪▒┘é╪د┘à ╪د┘╪ث╪│┘╪د┘',
  `request_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪╖┘╪ذ',
  `performed_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ح╪ش╪▒╪د╪ة ╪د┘╪ز╪╡┘ê┘è╪▒',
  `result_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪ز┘è╪ش╪ر',
  `findings` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘╪ز╪د╪خ╪ش ┘ê╪د┘╪ز┘é╪▒┘è╪▒',
  `report_path` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪د╪▒ ╪ز┘é╪▒┘è╪▒ ╪د┘╪ز╪╡┘ê┘è╪▒',
  `images_path` text COLLATE utf8mb4_general_ci COMMENT '┘à╪│╪د╪▒╪د╪ز ╪د┘╪╡┘ê╪▒',
  `status` enum('REQUESTED','SCHEDULED','PERFORMED','REPORTED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'REQUESTED',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `imaging_number` (`imaging_number`),
  KEY `fk_imaging_procedure` (`procedure_id`),
  KEY `fk_imaging_prescription` (`prescription_id`),
  KEY `fk_imaging_patient` (`patient_id`),
  KEY `fk_imaging_doctor` (`doctor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `inventory_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_categories` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `category_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪ز╪╡┘┘è┘ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `category_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪ز╪╡┘┘è┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `parent_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ز╪╡┘┘è┘ ╪د┘╪ث╪ذ',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `inventory_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_items` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `item_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘╪╡┘┘',
  `item_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪╡┘┘ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `item_name_ar` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪╡┘┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `category_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ز╪╡┘┘è┘',
  `unit_of_measure` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ê╪ص╪»╪ر ╪د┘┘é┘è╪د╪│',
  `location` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `min_stock` int DEFAULT '0',
  `max_stock` int DEFAULT '0',
  `has_expiry` tinyint(1) DEFAULT '0',
  `requires_prescription` tinyint(1) DEFAULT '0',
  `reorder_level` int DEFAULT '0' COMMENT '╪ص╪» ╪ح╪╣╪د╪»╪ر ╪د┘╪╖┘╪ذ',
  `current_stock` int NOT NULL DEFAULT '0' COMMENT '╪د┘┘â┘à┘è╪ر ╪د┘╪ص╪د┘┘è╪ر',
  `cost_price` decimal(12,4) DEFAULT '0.0000' COMMENT '╪│╪╣╪▒ ╪د┘╪ز┘â┘┘╪ر',
  `selling_price` decimal(12,4) DEFAULT '0.0000' COMMENT '╪│╪╣╪▒ ╪د┘╪ذ┘è╪╣',
  `supplier_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪▒╪»',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_inventory_items_category` (`category_id`),
  KEY `fk_inventory_items_supplier` (`supplier_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `inventory_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_transactions` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `transaction_type` enum('PURCHASE','SALE','ADJUSTMENT','RETURN','TRANSFER') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘╪ص╪▒┘â╪ر',
  `item_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╡┘┘',
  `quantity` int NOT NULL COMMENT '╪د┘┘â┘à┘è╪ر',
  `unit_cost` decimal(12,4) DEFAULT NULL COMMENT '╪ز┘â┘┘╪ر ╪د┘┘ê╪ص╪»╪ر',
  `total_cost` decimal(12,4) DEFAULT NULL COMMENT '╪د┘╪ز┘â┘┘╪ر ╪د┘╪ح╪ش┘à╪د┘┘è╪ر',
  `reference_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒╪ش╪╣',
  `reference_type` enum('PURCHASE_ORDER','SALE_INVOICE','ADJUSTMENT','TRANSFER') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à╪▒╪ش╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `transaction_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪▒┘â╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`),
  KEY `item_id` (`item_id`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `invoice_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `invoice_id` int NOT NULL,
  `service_id` int DEFAULT NULL,
  `item_description` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `item_description_ar` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` int NOT NULL DEFAULT '1',
  `unit_price` decimal(12,4) NOT NULL,
  `js_tooth` text COLLATE utf8mb4_general_ci,
  `total_price` decimal(12,4) NOT NULL,
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int NOT NULL,
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `invoice_id` (`invoice_id`),
  KEY `idx_service_id` (`service_id`)
) ENGINE=InnoDB AUTO_INCREMENT=18883 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `invoice_number_sequence`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_number_sequence` (
  `id` int NOT NULL AUTO_INCREMENT,
  `table_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `year` year NOT NULL,
  `last_number` int NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_table_year` (`table_name`,`year`)
) ENGINE=InnoDB AUTO_INCREMENT=23006 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `invoice_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_payments` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `invoice_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘',
  `amount_in_invoice_currency` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪ذ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET') COLLATE utf8mb4_general_ci DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣/╪د┘╪┤┘è┘â',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`),
  KEY `idx_invoice_id` (`invoice_id`),
  KEY `idx_payment_date` (`payment_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `invoices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `doctor_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ/╪د┘┘à╪╣╪د┘╪ش (╪╖╪ذ┘è╪ذ╪î ┘┘┘è╪î ┘à┘à╪▒╪╢) ┘à┘ ╪ش╪»┘ê┘ ╪د┘┘à┘ê╪╕┘┘è┘',
  `invoice_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `due_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `subtotal` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ش┘à┘ê╪╣ ╪د┘╪ش╪▓╪خ┘è',
  `tax_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╢╪▒┘è╪ذ╪ر',
  `discount_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪«╪╡┘à',
  `total_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `paid_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `remaining_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è',
  `is_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪د┘╪»┘╪╣ ╪ذ╪د┘┘â╪د┘à┘',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `status` enum('DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'DRAFT' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `direction` enum('INCOMING') COLLATE utf8mb4_general_ci DEFAULT 'INCOMING' COMMENT '╪د╪ز╪ش╪د┘ç ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `is_installment` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘è ╪╣┘┘ë ╪ث┘é╪│╪د╪╖',
  `installment_plan` text COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘╪ث┘é╪│╪د╪╖',
  `discount_percentage` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪«╪╡┘à',
  `discount_reason` text COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪«╪╡┘à',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `printed_count` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪▒╪د╪ز ╪╖╪ذ╪د╪╣╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `first_printed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ث┘ê┘ ╪╖╪ذ╪د╪╣╪ر',
  `is_locked` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à┘é┘┘╪ر ╪ذ╪╣╪» ╪د┘╪╖╪ذ╪د╪╣╪ر',
  `treatment_plan_id` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_invoices_patient` (`patient_id`),
  KEY `fk_invoices_visit` (`visit_id`),
  KEY `idx_direction` (`direction`),
  KEY `idx_invoices_doctor` (`doctor_id`),
  KEY `idx_inv_pat_status` (`patient_id`,`status`),
  KEY `idx_inv_date` (`invoice_date`),
  KEY `fk_invoices_tplan` (`treatment_plan_id`),
  CONSTRAINT `fk_invoices_tplan` FOREIGN KEY (`treatment_plan_id`) REFERENCES `treatment_plans` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=7595 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lab_invoice_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lab_invoice_items` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `lab_invoice_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪«╪ز╪ذ╪▒',
  `lab_request_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪╖┘╪ذ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `description` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘┘ê╪╡┘',
  `description_ar` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `quantity` int NOT NULL DEFAULT '1' COMMENT '╪د┘┘â┘à┘è╪ر',
  `unit_price` decimal(12,4) NOT NULL COMMENT '╪│╪╣╪▒ ╪د┘┘ê╪ص╪»╪ر',
  `total_price` decimal(12,4) NOT NULL COMMENT '╪د┘╪│╪╣╪▒ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  PRIMARY KEY (`id`),
  KEY `lab_invoice_id` (`lab_invoice_id`),
  KEY `lab_request_id` (`lab_request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lab_invoices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lab_invoices` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `lab_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `invoice_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `due_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `subtotal` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ش┘à┘ê╪╣ ╪د┘╪ش╪▓╪خ┘è',
  `tax_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╢╪▒┘è╪ذ╪ر',
  `discount_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪«╪╡┘à',
  `total_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `paid_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `remaining_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `status` enum('DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'DRAFT' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`),
  UNIQUE KEY `invoice_number` (`invoice_number`),
  KEY `lab_id` (`lab_id`),
  KEY `idx_invoice_date` (`invoice_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lab_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lab_payments` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `payment_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪│╪»╪د╪»',
  `lab_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `lab_invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪«╪ز╪ذ╪▒',
  `amount` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `payment_method` enum('CASH','BANK_TRANSFER','CHECK','CREDIT_CARD') COLLATE utf8mb4_general_ci DEFAULT 'BANK_TRANSFER' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `bank_reference` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪▒╪ش╪╣ ╪د┘╪ذ┘┘â┘è',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','FAILED','REFUNDED') COLLATE utf8mb4_general_ci DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_number` (`payment_number`),
  KEY `lab_id` (`lab_id`),
  KEY `lab_invoice_id` (`lab_invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lab_request_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lab_request_items` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `lab_request_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪╖┘╪ذ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `service_type_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ┘┘ê╪╣ ╪د┘╪«╪»┘à╪ر',
  `description` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘┘ê╪╡┘',
  `description_ar` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `quantity` int NOT NULL DEFAULT '1' COMMENT '╪د┘┘â┘à┘è╪ر',
  `unit_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪│╪╣╪▒ ╪د┘┘ê╪ص╪»╪ر',
  `total_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘╪│╪╣╪▒ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  PRIMARY KEY (`id`),
  KEY `lab_request_id` (`lab_request_id`),
  KEY `service_type_id` (`service_type_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lab_request_revisions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lab_request_revisions` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `lab_request_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪╖┘╪ذ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `revision_number` int NOT NULL DEFAULT '1' COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪د╪ش╪╣╪ر',
  `revision_notes` text COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ╪د┘┘à╪▒╪د╪ش╪╣╪ر',
  `technical_notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ┘┘┘è╪ر',
  `aesthetic_notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ╪ش┘à╪د┘┘è╪ر',
  `functional_notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ┘ê╪╕┘è┘┘è╪ر',
  `requested_by` int DEFAULT NULL COMMENT '╪╖┘╪ذ ╪ذ┘ê╪د╪│╪╖╪ر',
  `completed_by` int DEFAULT NULL COMMENT '╪ث┘╪ش╪▓ ╪ذ┘ê╪د╪│╪╖╪ر',
  `requested_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪╖┘╪ذ',
  `completed_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪ش╪د╪▓',
  `status` enum('PENDING','IN_PROGRESS','COMPLETED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING' COMMENT '╪ص╪د┘╪ر ╪د┘┘à╪▒╪د╪ش╪╣╪ر',
  PRIMARY KEY (`id`),
  KEY `lab_request_id` (`lab_request_id`),
  KEY `requested_by` (`requested_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lab_request_status_history`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lab_request_status_history` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `lab_request_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪╖┘╪ذ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `status` enum('REQUESTED','SENT_TO_LAB','IN_PROGRESS','READY','DELIVERED','RETURNED','APPROVED','REJECTED','CANCELLED') COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪ص╪د┘╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `changed_by` int DEFAULT NULL COMMENT '╪ز┘à ╪د┘╪ز╪║┘è┘è╪▒ ╪ذ┘ê╪د╪│╪╖╪ر',
  `changed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ز╪║┘è┘è╪▒',
  PRIMARY KEY (`id`),
  KEY `lab_request_id` (`lab_request_id`),
  KEY `changed_by` (`changed_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lab_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lab_requests` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `request_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪╖┘╪ذ',
  `request_type` enum('LAB_TEST','PROSTHETIC') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘╪╖┘╪ذ',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `request_source` enum('VISIT_PROCEDURE','PRESCRIPTION','DIRECT') COLLATE utf8mb4_general_ci DEFAULT 'VISIT_PROCEDURE',
  `prescription_id` int DEFAULT NULL,
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `lab_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `service_type_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ┘┘ê╪╣ ╪د┘╪«╪»┘à╪ر',
  `request_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪╖┘╪ذ',
  `required_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `work_description` text COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘ê╪╡┘ ╪د┘╪╣┘à┘',
  `work_description_ar` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪د┘╪╣┘à┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `tooth_numbers` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `instructions` text COLLATE utf8mb4_general_ci COMMENT '╪ز╪╣┘┘è┘à╪د╪ز',
  `shade` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘┘ê┘ (┘┘╪ث╪│┘╪د┘)',
  `material` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪د╪»╪ر',
  `specifications` longtext COLLATE utf8mb4_general_ci COMMENT '┘à┘ê╪د╪╡┘╪د╪ز ╪ح╪╢╪د┘┘è╪ر JSON',
  `status` enum('REQUESTED','SENT_TO_LAB','IN_PROGRESS','READY','DELIVERED','RETURNED','APPROVED','REJECTED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'REQUESTED' COMMENT '╪ص╪د┘╪ر ╪د┘╪╖┘╪ذ',
  `priority` enum('LOW','NORMAL','HIGH','URGENT') COLLATE utf8mb4_general_ci DEFAULT 'NORMAL' COMMENT '╪د┘╪ث┘ê┘┘ê┘è╪ر',
  `cost_estimate` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘╪ز┘â┘┘╪ر ╪د┘╪ز┘é╪»┘è╪▒┘è╪ر',
  `final_cost` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘╪ز┘â┘┘╪ر ╪د┘┘┘ç╪د╪خ┘è╪ر',
  `selling_price` decimal(12,4) DEFAULT '0.0000' COMMENT '╪│╪╣╪▒ ╪د┘╪ذ┘è╪╣',
  `profit_margin` decimal(5,2) DEFAULT '0.00' COMMENT '┘ç╪د┘à╪┤ ╪د┘╪▒╪ذ╪ص',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `sent_date` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح╪▒╪│╪د┘',
  `received_date` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز┘╪د┘à',
  `lab_received_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د╪│╪ز┘╪د┘à ╪د┘┘à╪«╪ز╪ذ╪▒',
  `lab_completed_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ح┘╪ش╪د╪▓ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `expected_delivery_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ز╪│┘┘è┘à ╪د┘┘à╪ز┘ê┘é╪╣',
  `actual_delivery_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ز╪│┘┘è┘à ╪د┘┘╪╣┘┘è',
  `billed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘┘ê╪ز╪▒╪ر',
  `paid_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `doctor_notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ╪د┘╪╖╪ذ┘è╪ذ',
  `lab_notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ╪د┘┘à╪«╪ز╪ذ╪▒',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `received_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪│╪ز┘┘à',
  `is_billed_to_patient` int NOT NULL DEFAULT '0',
  `is_paid_to_lab` int DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `request_number` (`request_number`),
  KEY `patient_id` (`patient_id`),
  KEY `doctor_id` (`doctor_id`),
  KEY `lab_id` (`lab_id`),
  KEY `service_type_id` (`service_type_id`),
  KEY `idx_request_date` (`request_date`),
  KEY `idx_status` (`status`),
  KEY `fk_lab_requests_prescription` (`prescription_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lab_service_prices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lab_service_prices` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `lab_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `service_type_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ┘┘ê╪╣ ╪د┘╪«╪»┘à╪ر',
  `cost_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪│╪╣╪▒ ╪د┘╪ز┘â┘┘╪ر',
  `selling_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪│╪╣╪▒ ╪د┘╪ذ┘è╪╣',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_lab_service` (`lab_id`,`service_type_id`),
  KEY `service_type_id` (`service_type_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `lab_service_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lab_service_types` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `type_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘┘┘ê╪╣',
  `type_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘┘ê╪╣ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `type_name_ar` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘┘ê╪╣ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `lab_type` enum('DENTAL','MEDICAL','PROSTHETIC') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `work_type` enum('CROWN','BRIDGE','DENTURE','IMPLANT','ORTHODONTIC','ANALYSIS','CULTURE','OTHER') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê╪╣ ╪د┘╪╣┘à┘',
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `estimated_duration` int DEFAULT '7' COMMENT '╪د┘┘à╪»╪ر ╪د┘┘à┘é╪»╪▒╪ر',
  `standard_cost` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘╪ز┘â┘┘╪ر ╪د┘┘é┘è╪د╪│┘è╪ر',
  `standard_price` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘╪│╪╣╪▒ ╪د┘┘é┘è╪د╪│┘è',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`),
  UNIQUE KEY `type_code` (`type_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `laboratories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `laboratories` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `lab_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `lab_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à╪«╪ز╪ذ╪▒ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `lab_name_ar` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à╪«╪ز╪ذ╪▒ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `lab_type` enum('DENTAL','MEDICAL','PROSTHETIC') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'DENTAL' COMMENT '┘┘ê╪╣ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `contact_person` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪┤╪«╪╡ ╪د┘╪د╪ز╪╡╪د┘',
  `phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘ç╪د╪ز┘',
  `mobile` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪ص┘à┘ê┘',
  `email` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ذ╪▒┘è╪» ╪د┘╪ح┘┘â╪ز╪▒┘ê┘┘è',
  `address` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪╣┘┘ê╪د┘',
  `city` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪»┘è┘╪ر',
  `country` varchar(100) COLLATE utf8mb4_general_ci DEFAULT '╪ز╪▒┘â┘è╪د' COMMENT '╪د┘╪»┘ê┘╪ر',
  `specialization` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ز╪«╪╡╪╡',
  `turnaround_time` int DEFAULT NULL COMMENT '┘ê┘é╪ز ╪د┘╪ز┘┘┘è╪░ ╪د┘┘à╪ز┘ê┘é╪╣',
  `account_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪ص╪│╪د╪ذ',
  `tax_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪▒┘é┘à ╪د┘╪╢╪▒┘è╪ذ┘è',
  `commercial_register` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪│╪ش┘ ╪د┘╪ز╪ش╪د╪▒┘è',
  `payment_terms` text COLLATE utf8mb4_general_ci COMMENT '╪┤╪▒┘ê╪╖ ╪د┘╪»┘╪╣',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â',
  `bank_account_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪ص╪│╪د╪ذ ╪د┘╪ذ┘┘â┘è',
  `iban` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ت┘è╪ذ╪د┘',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `credit_limit` decimal(12,4) DEFAULT '0.0000' COMMENT '╪ص╪» ╪د┘╪د╪خ╪ز┘à╪د┘',
  `current_balance` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘╪▒╪╡┘è╪» ╪د┘╪ص╪د┘┘è',
  `payment_method` enum('CASH','BANK_TRANSFER','CHECK','CREDIT') COLLATE utf8mb4_general_ci DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `quality_rating` decimal(2,1) DEFAULT '0.0' COMMENT '╪ز┘é┘è┘è┘à ╪د┘╪ش┘ê╪»╪ر',
  `delivery_speed_rating` decimal(2,1) DEFAULT '0.0' COMMENT '╪ز┘é┘è┘è┘à ╪│╪▒╪╣╪ر ╪د┘╪ز╪│┘┘è┘à',
  `is_approved` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘ê ┘à╪╣╪ز┘à╪»',
  `approved_by` int DEFAULT NULL COMMENT '┘à╪╣╪ز┘à╪» ╪ذ┘ê╪د╪│╪╖╪ر',
  `approved_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪╣╪ز┘à╪د╪»',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `lab_code` (`lab_code`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `login_throttles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `login_throttles` (
  `id` int NOT NULL AUTO_INCREMENT,
  `ip_address` varchar(45) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪╣┘┘ê╪د┘ IP ┘┘┘à╪ص╪د┘ê┘╪ر',
  `attempts` int NOT NULL DEFAULT '0' COMMENT '╪╣╪»╪» ╪د┘┘à╪ص╪د┘ê┘╪د╪ز ╪د┘┘╪د╪┤┘╪ر ┘┘è ╪د┘┘╪د┘╪░╪ر',
  `first_attempt` datetime DEFAULT NULL COMMENT '╪▓┘à┘ ╪ث┘ê┘ ┘à╪ص╪د┘ê┘╪ر ┘┘è ╪د┘┘╪د┘╪░╪ر',
  `blocked_until` datetime DEFAULT NULL COMMENT '╪ص╪╕╪▒ ╪ص╪ز┘ë ┘ç╪░╪د ╪د┘┘ê┘é╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_ip` (`ip_address`),
  KEY `idx_blocked_until` (`blocked_until`)
) ENGINE=InnoDB AUTO_INCREMENT=322 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `material_sales`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `material_sales` (
  `id` int NOT NULL AUTO_INCREMENT,
  `invoice_id` int NOT NULL,
  `invoice_item_id` int DEFAULT NULL,
  `procedure_materials_id` int DEFAULT NULL,
  `inventory_item_id` int DEFAULT NULL,
  `material_name` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(10,2) NOT NULL DEFAULT '1.00',
  `unit_price` decimal(12,2) NOT NULL DEFAULT '0.00',
  `total_price` decimal(12,2) NOT NULL DEFAULT '0.00',
  `cost_price` decimal(12,2) NOT NULL DEFAULT '0.00',
  `profit` decimal(12,2) NOT NULL DEFAULT '0.00',
  `patient_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `receipt_id` int DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  `cancelled_by` int DEFAULT NULL,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ms_invoice` (`invoice_id`),
  KEY `idx_ms_item` (`inventory_item_id`),
  KEY `idx_ms_receipt` (`receipt_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `medical_lab_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medical_lab_orders` (
  `id` int NOT NULL AUTO_INCREMENT,
  `order_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `patient_id` int NOT NULL,
  `doctor_id` int DEFAULT NULL,
  `status` enum('PENDING','IN_PROGRESS','COMPLETED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `medical_record_diagnoses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medical_record_diagnoses` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `medical_record_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪│╪ش┘ ╪د┘╪╖╪ذ┘è',
  `diagnosis_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ز╪┤╪«┘è╪╡',
  `diagnosis_type` enum('PRIMARY','SECONDARY','DIFFERENTIAL','RULE_OUT') COLLATE utf8mb4_general_ci DEFAULT 'PRIMARY' COMMENT '┘┘ê╪╣ ╪د┘╪ز╪┤╪«┘è╪╡',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `is_confirmed` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪ز╪ث┘â┘è╪» ╪د┘╪ز╪┤╪«┘è╪╡',
  `confirmed_date` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ز╪ث┘â┘è╪»',
  `confirmed_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ث┘â╪»',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  PRIMARY KEY (`id`),
  KEY `medical_record_id` (`medical_record_id`),
  KEY `diagnosis_id` (`diagnosis_id`),
  KEY `confirmed_by` (`confirmed_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `medical_records`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medical_records` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘╪│╪ش┘',
  `record_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪│╪ش┘ ╪د┘╪╖╪ذ┘è',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `record_type` enum('INITIAL','FOLLOW_UP','EMERGENCY','CONSULTATION','PROCEDURE') COLLATE utf8mb4_general_ci DEFAULT 'INITIAL' COMMENT '┘┘ê╪╣ ╪د┘╪│╪ش┘',
  `record_date` datetime DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪│╪ش┘',
  `chief_complaint` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪┤┘â┘ê┘ë ╪د┘╪▒╪خ┘è╪│┘è╪ر',
  `history_of_present_illness` text COLLATE utf8mb4_general_ci COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à╪▒╪╢ ╪د┘╪ص╪د┘┘è',
  `past_medical_history` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪│╪ش┘ ╪د┘╪╖╪ذ┘è ╪د┘┘à╪د╪╢┘è',
  `family_history` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ز╪د╪▒┘è╪« ╪د┘╪╣╪د╪خ┘┘è',
  `social_history` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ز╪د╪▒┘è╪« ╪د┘╪د╪ش╪ز┘à╪د╪╣┘è',
  `review_of_systems` text COLLATE utf8mb4_general_ci COMMENT '┘à╪▒╪د╪ش╪╣╪ر ╪د┘╪ث╪ش┘ç╪▓╪ر',
  `physical_examination` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘╪ص╪╡ ╪د┘╪│╪▒┘è╪▒┘è',
  `assessment` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ز┘é┘è┘è┘à',
  `diagnosis` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ز╪┤╪«┘è╪╡ ╪د┘┘╪╡┘è',
  `treatment_plan` text COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘╪╣┘╪د╪ش',
  `procedures_done` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ح╪ش╪▒╪د╪ة╪د╪ز ╪د┘┘à┘┘╪░╪ر',
  `recommendations` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ز┘ê╪╡┘è╪د╪ز',
  `follow_up_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à╪ز╪د╪ذ╪╣╪ر',
  `status` enum('ACTIVE','COMPLETED','FOLLOW_UP','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'ACTIVE' COMMENT '╪ص╪د┘╪ر ╪د┘╪│╪ش┘',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  PRIMARY KEY (`id`),
  UNIQUE KEY `record_number` (`record_number`),
  KEY `patient_id` (`patient_id`),
  KEY `doctor_id` (`doctor_id`),
  KEY `visit_id` (`visit_id`),
  KEY `fk_medical_records_created_by` (`created_by`),
  KEY `fk_medical_records_updated_by` (`updated_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `medications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medications` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘╪»┘ê╪د╪ة',
  `medication_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘╪»┘ê╪د╪ة',
  `medication_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪»┘ê╪د╪ة ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `medication_name_ar` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪»┘ê╪د╪ة ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `generic_name` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘╪╣┘┘à┘è (Generic)',
  `category` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪ز╪╡┘┘è┘ ╪د┘╪»┘ê╪د╪ة',
  `dosage_form` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪┤┘â┘ ╪د┘╪ش╪▒╪╣╪ر (╪ص╪ذ┘ê╪ذ╪î ╪┤╪▒╪د╪ذ..)',
  `strength` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ز╪▒┘â┘è╪▓',
  `unit` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ê╪ص╪»╪ر ╪د┘┘é┘è╪د╪│',
  `instructions` text COLLATE utf8mb4_general_ci COMMENT '╪ز╪╣┘┘è┘à╪د╪ز ╪د┘╪د╪│╪ز╪«╪»╪د┘à',
  `instructions_ar` text COLLATE utf8mb4_general_ci COMMENT '╪ز╪╣┘┘è┘à╪د╪ز ╪د┘╪د╪│╪ز╪«╪»╪د┘à ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `side_effects` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ث╪╣╪▒╪د╪╢ ╪د┘╪ش╪د┘╪ذ┘è╪ر',
  `contraindications` text COLLATE utf8mb4_general_ci COMMENT '┘à┘ê╪د┘╪╣ ╪د┘╪د╪│╪ز╪«╪»╪د┘à',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `medication_code` (`medication_code`)
) ENGINE=InnoDB AUTO_INCREMENT=31 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `message_actions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `message_actions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `message_id` int NOT NULL,
  `assigned_to_user_id` int NOT NULL,
  `action_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `status` enum('pending','completed','cancelled','rejected') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'pending',
  `taken_by_user_id` int DEFAULT NULL,
  `taken_at` timestamp NULL DEFAULT NULL,
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `message_id` (`message_id`),
  KEY `idx_status` (`status`),
  KEY `idx_assigned_to` (`assigned_to_user_id`),
  KEY `idx_taken_by` (`taken_by_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `message_queue`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `message_queue` (
  `id` int NOT NULL AUTO_INCREMENT,
  `chat_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `message` text COLLATE utf8mb4_general_ci NOT NULL,
  `parse_mode` varchar(20) COLLATE utf8mb4_general_ci DEFAULT 'Markdown',
  `priority` tinyint DEFAULT '0',
  `attempts` int DEFAULT '0',
  `max_attempts` int DEFAULT '3',
  `status` enum('pending','processing','sent','failed') COLLATE utf8mb4_general_ci DEFAULT 'pending',
  `error_message` text COLLATE utf8mb4_general_ci,
  `scheduled_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `message_reads`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `message_reads` (
  `id` int NOT NULL AUTO_INCREMENT,
  `message_id` int NOT NULL,
  `user_id` int NOT NULL,
  `read_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_message_user` (`message_id`,`user_id`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2026 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `message_transfers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `message_transfers` (
  `id` int NOT NULL AUTO_INCREMENT,
  `message_id` int NOT NULL,
  `from_user_id` int NOT NULL,
  `to_user_id` int NOT NULL,
  `transfer_note` text COLLATE utf8mb4_general_ci,
  `transferred_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `from_user_id` (`from_user_id`),
  KEY `to_user_id` (`to_user_id`),
  KEY `idx_message` (`message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `messages` (
  `id` int NOT NULL AUTO_INCREMENT,
  `conversation_id` int DEFAULT NULL,
  `sender_id` int NOT NULL,
  `parent_id` int DEFAULT NULL,
  `type` enum('text','action','notification','system') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'text',
  `content` text COLLATE utf8mb4_general_ci NOT NULL,
  `attachments` longtext COLLATE utf8mb4_general_ci,
  `action_type` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `action_module` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `action_id` int DEFAULT NULL,
  `requires_action` tinyint(1) DEFAULT '0',
  `is_transfered` tinyint(1) DEFAULT '0',
  `transfered_from_user_id` int DEFAULT NULL,
  `original_sender_id` int DEFAULT NULL,
  `forwarded_by_id` int DEFAULT NULL,
  `forwarded_at` datetime DEFAULT NULL,
  `status` varchar(20) COLLATE utf8mb4_general_ci DEFAULT 'sent',
  `is_deleted` tinyint(1) DEFAULT '0',
  `deleted_by_id` int DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `original_sender_id` (`original_sender_id`),
  KEY `idx_conversation` (`conversation_id`),
  KEY `idx_sender` (`sender_id`),
  KEY `idx_status` (`status`),
  KEY `idx_requires_action` (`requires_action`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_parent` (`parent_id`),
  KEY `idx_forwarded_by` (`forwarded_by_id`),
  KEY `idx_transfered_from` (`transfered_from_user_id`),
  KEY `fk_messages_updated_by` (`updated_by`),
  KEY `fk_messages_deleted_by` (`deleted_by`)
) ENGINE=InnoDB AUTO_INCREMENT=33435 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `modules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `modules` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘┘ê╪ص╪»╪ر',
  `parent_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘ê╪ص╪»╪ر ╪د┘╪ث╪ذ (┘┘┘ç╪▒┘à┘è╪ر)',
  `sort_order` int DEFAULT '0' COMMENT '╪ز╪▒╪ز┘è╪ذ ╪د┘╪╣╪▒╪╢',
  `module_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘ê╪ص╪»╪ر ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `module_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘ê╪ص╪»╪ر ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `module_key` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘à┘╪ز╪د╪ص ╪د┘┘ê╪ص╪»╪ر ╪د┘╪ذ╪▒┘à╪ش┘è',
  `description` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪د┘┘ê╪ص╪»╪ر',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪د┘┘ê╪ص╪»╪ر ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `icon` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪ث┘è┘é┘ê┘╪ر ╪د┘┘ê╪ص╪»╪ر',
  `route` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪د╪▒ ╪د┘┘ê╪╡┘ê┘ ┘┘┘ê╪ص╪»╪ر',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖ (1 ┘╪┤╪╖)',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_module_key` (`module_key`)
) ENGINE=InnoDB AUTO_INCREMENT=127 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `notification_tracking`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notification_tracking` (
  `id` int NOT NULL AUTO_INCREMENT,
  `notification_id` int NOT NULL,
  `user_id` int DEFAULT NULL,
  `employee_id` int DEFAULT NULL,
  `action_type` enum('SENT','VIEWED','REPLIED','FORWARDED','ACTION_TAKEN','RECEIVED_FORWARD') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'SENT',
  `action_date` datetime DEFAULT CURRENT_TIMESTAMP,
  `viewed_at` datetime DEFAULT NULL,
  `details` text COLLATE utf8mb4_general_ci,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `operating_expenses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `operating_expenses` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `expense_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪╡╪▒┘ê┘',
  `payment_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪»┘╪╣╪ر ┘┘è payments ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر ╪ذ┘ç╪░╪د ╪د┘┘à╪╡╪▒┘ê┘',
  `disbursement_id` int DEFAULT NULL,
  `expense_category_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ┘╪خ╪ر ╪د┘┘à╪╡╪▒┘ê┘',
  `expense_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à╪╡╪▒┘ê┘',
  `amount` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `amount_in_base_currency` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪ذ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر',
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','SHAM_CASH') COLLATE utf8mb4_general_ci DEFAULT 'CASH',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣',
  `attachment_path` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪د╪▒ ╪د┘┘à╪▒┘┘é',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `beneficiary` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `cost_center_id` int DEFAULT NULL,
  `department_id` int DEFAULT NULL,
  `tax_rate` decimal(5,2) DEFAULT NULL,
  `tax_amount` decimal(12,4) DEFAULT NULL,
  `bank_account` varchar(60) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approval_status` enum('DRAFT','PENDING_APPROVAL','APPROVED','REJECTED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'APPROVED',
  `requested_by` int DEFAULT NULL,
  `approved_by` int DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `accrual_type` enum('CURRENT','PREPAID','ACCRUED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CURRENT',
  `period_from` date DEFAULT NULL,
  `period_to` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `expense_number` (`expense_number`),
  KEY `expense_category_id` (`expense_category_id`),
  KEY `expense_date` (`expense_date`),
  KEY `idx_oe_payment` (`payment_id`),
  KEY `fk_oe_department` (`department_id`),
  CONSTRAINT `fk_oe_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=38 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_activity_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_activity_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL,
  `log_date` date DEFAULT NULL,
  `steps` int DEFAULT NULL COMMENT '╪«╪╖┘ê╪د╪ز ╪د┘┘à╪┤┘è',
  `exercise_type` enum('AEROBIC','RESISTANCE','MIXED') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê╪╣ ╪د┘╪ز┘à╪▒┘è┘',
  `exercise_duration_min` int DEFAULT NULL COMMENT '┘à╪»╪ر ╪د┘╪ز┘à╪▒┘è┘ ╪»┘é┘è┘é╪ر',
  `sessions_per_week` int DEFAULT NULL COMMENT '┘à╪▒╪د╪ز ╪د┘╪ز┘à╪▒┘è┘ ╪ث╪│╪ذ┘ê╪╣┘è╪د┘ï',
  `resting_hr` int DEFAULT NULL COMMENT '┘╪ذ╪╢ ╪د┘╪▒╪د╪ص╪ر',
  `exercise_hr` int DEFAULT NULL COMMENT '┘╪ذ╪╢ ╪ث╪س┘╪د╪ة ╪د┘╪ز┘à╪▒┘è┘',
  `grip_strength_kg` decimal(6,2) DEFAULT NULL COMMENT '┘é┘ê╪ر ╪د┘┘é╪ذ╪╢╪ر ┘â╪║',
  `notes` text COLLATE utf8mb4_general_ci,
  `recorded_by` int DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pal_patient` (`patient_id`),
  CONSTRAINT `fk_pal_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_bio_results`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_bio_results` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL,
  `tested_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `fasting_glucose` decimal(6,2) DEFAULT NULL COMMENT '╪│┘â╪▒ ╪╡╪د╪خ┘à',
  `postprandial_glucose` decimal(6,2) DEFAULT NULL COMMENT '╪│┘â╪▒ ┘╪د╪╖╪▒',
  `cholesterol_total` decimal(6,2) DEFAULT NULL COMMENT '┘â┘ê┘┘è╪│╪ز╪▒┘ê┘ ┘â┘┘è',
  `ldl` decimal(6,2) DEFAULT NULL COMMENT 'LDL',
  `hdl` decimal(6,2) DEFAULT NULL COMMENT 'HDL',
  `triglycerides` decimal(6,2) DEFAULT NULL COMMENT '╪»┘ç┘ê┘ ╪س┘╪د╪س┘è╪ر',
  `tsh` decimal(6,2) DEFAULT NULL COMMENT 'TSH',
  `t3` decimal(6,2) DEFAULT NULL COMMENT 'T3',
  `t4` decimal(6,2) DEFAULT NULL COMMENT 'T4',
  `vit_d` decimal(6,2) DEFAULT NULL COMMENT '┘┘è╪ز╪د┘à┘è┘ D',
  `vit_b12` decimal(8,2) DEFAULT NULL COMMENT '┘┘è╪ز╪د┘à┘è┘ B12',
  `ferritin` decimal(8,2) DEFAULT NULL COMMENT '┘┘è╪▒┘è╪ز┘è┘',
  `cortisol` decimal(8,2) DEFAULT NULL COMMENT '┘â┘ê╪▒╪ز┘è╪▓┘ê┘',
  `homa_ir` decimal(5,2) DEFAULT NULL COMMENT '┘à┘é╪د┘ê┘à╪ر ╪د┘╪ث┘╪│┘ê┘┘è┘ HOMA-IR',
  `notes` text COLLATE utf8mb4_general_ci,
  `recorded_by` int DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pbr_patient` (`patient_id`),
  CONSTRAINT `fk_pbr_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_body_measurements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_body_measurements` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL,
  `measured_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `weight` decimal(6,2) DEFAULT NULL COMMENT '╪د┘┘ê╪▓┘ ┘â╪║',
  `height` decimal(5,2) DEFAULT NULL COMMENT '╪د┘╪╖┘ê┘ ╪│┘à',
  `waist` decimal(6,2) DEFAULT NULL COMMENT '┘à╪ص┘è╪╖ ╪د┘╪«╪╡╪▒ ╪│┘à',
  `abdomen` decimal(6,2) DEFAULT NULL COMMENT '┘à╪ص┘è╪╖ ╪د┘╪ذ╪╖┘ ╪│┘à',
  `hips` decimal(6,2) DEFAULT NULL COMMENT '┘à╪ص┘è╪╖ ╪د┘╪ث╪▒╪»╪د┘ ╪│┘à',
  `chest` decimal(6,2) DEFAULT NULL COMMENT '┘à╪ص┘è╪╖ ╪د┘╪╡╪»╪▒ ╪│┘à',
  `arm` decimal(6,2) DEFAULT NULL COMMENT '┘à╪ص┘è╪╖ ╪د┘╪░╪▒╪د╪╣ ╪│┘à',
  `thigh` decimal(6,2) DEFAULT NULL COMMENT '┘à╪ص┘è╪╖ ╪د┘┘╪«╪░ ╪│┘à',
  `body_fat_pct` decimal(5,2) DEFAULT NULL COMMENT '┘╪│╪ذ╪ر ╪د┘╪»┘ç┘ê┘ %',
  `smm` decimal(6,2) DEFAULT NULL COMMENT '╪د┘┘â╪ز┘╪ر ╪د┘╪╣╪╢┘┘è╪ر SMM',
  `water_intra` decimal(6,2) DEFAULT NULL COMMENT '╪د┘┘à╪د╪ة ╪»╪د╪«┘ ╪د┘╪«┘╪د┘è╪د ┘╪ز╪▒',
  `water_extra` decimal(6,2) DEFAULT NULL COMMENT '╪د┘┘à╪د╪ة ╪«╪د╪▒╪ش ╪د┘╪«┘╪د┘è╪د ┘╪ز╪▒',
  `notes` text COLLATE utf8mb4_general_ci,
  `recorded_by` int DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pbm_patient` (`patient_id`),
  CONSTRAINT `fk_pbm_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_credit_consumptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_credit_consumptions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_credit_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▒╪╡┘è╪» ╪د┘┘à╪│╪ز┘ç┘┘â',
  `patient_id` int NOT NULL,
  `invoice_id` int DEFAULT NULL COMMENT '╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘╪ز┘è ╪د╪│╪ز┘┘ç┘┘â ╪د┘╪▒╪╡┘è╪» ╪╣┘┘è┘ç╪د',
  `receivable_id` int DEFAULT NULL COMMENT '╪│┘╪» ╪د┘┘é╪ذ╪╢ ╪د┘┘╪د╪ز╪ش ╪╣┘ ╪د┘╪د╪│╪ز┘ç┘╪د┘â',
  `amount_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪│╪ز┘ç┘┘â ╪ذ╪د┘╪»┘ê┘╪د╪▒',
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reversed_at` datetime DEFAULT NULL,
  `reversed_by` int DEFAULT NULL,
  `reversal_receipt_id` int DEFAULT NULL,
  `reversal_entry_id` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_patient_credit_consumptions_credit` (`patient_credit_id`),
  KEY `idx_patient_credit_consumptions_patient` (`patient_id`),
  KEY `idx_invoice_id` (`invoice_id`),
  KEY `idx_receivable_id` (`receivable_id`)
) ENGINE=InnoDB AUTO_INCREMENT=90 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_credits`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_credits` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `credit_usd` decimal(12,4) NOT NULL COMMENT '┘é┘è┘à╪ر ╪د┘╪▒╪╡┘è╪» ╪ذ╪د┘╪»┘ê┘╪د╪▒ (USD)',
  `original_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣╪ر ╪د┘╪ث╪╡┘┘è╪ر',
  `original_amount` decimal(12,4) DEFAULT NULL COMMENT '┘à╪ذ┘╪║ ╪د┘╪»┘╪╣╪ر ╪ذ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪╡┘┘è╪ر',
  `original_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ╪د┘╪ث╪╡┘┘è',
  `source_receipt_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪│┘╪» ╪د┘┘é╪ذ╪╢ ┘à┘ ┘┘ê╪╣ ADVANCE',
  `source_invoice_id` int DEFAULT NULL COMMENT '╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘╪ز┘è ┘╪ز╪ش ╪╣┘┘ç╪د ╪د┘┘╪د╪خ╪╢',
  `status` enum('ACTIVE','PARTIAL','CONSUMED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'ACTIVE',
  `remaining_usd` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘╪▒╪╡┘è╪» ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪د┘╪»┘ê┘╪د╪▒',
  `cancellation_reason` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪│╪ذ╪ذ ╪د┘╪ح┘╪║╪د╪ة',
  `cancelled_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ث┘╪║┘ë',
  `cancelled_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪║╪د╪ة',
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_patient_credits_patient` (`patient_id`),
  KEY `idx_patient_credits_status` (`status`),
  KEY `idx_patient_credits_cancelled_by` (`cancelled_by`),
  KEY `idx_patient_credits_cancelled_at` (`cancelled_at`)
) ENGINE=InnoDB AUTO_INCREMENT=150 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_files`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_files` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `patient_id` int NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒┘è╪╢',
  `visit_id` int DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪▓┘è╪د╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖ ╪ذ┘ç╪د',
  `original_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à┘┘ ╪د┘╪ث╪╡┘┘è',
  `stored_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à┘┘ ╪د┘┘à╪«╪▓┘',
  `file_path` varchar(500) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘à╪│╪د╪▒ ╪د┘┘à┘┘',
  `file_size` int DEFAULT NULL COMMENT '╪ص╪ش┘à ╪د┘┘à┘┘ ╪ذ╪د┘╪ذ╪د┘è╪ز',
  `file_type` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à┘┘',
  `mime_type` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê╪╣ MIME',
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪ذ┘è╪د┘ ╪ص┘ê┘ ╪د┘┘à┘┘',
  `upload_date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ح╪╢╪د┘╪ر ╪د┘┘à┘┘',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `uploaded_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪▒┘╪╣ ╪د┘┘à┘┘',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_patient_id` (`patient_id`),
  KEY `idx_upload_date` (`upload_date`),
  KEY `fk_patient_files_uploaded_by` (`uploaded_by`),
  KEY `idx_visit_id` (`visit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=84 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_health_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_health_profiles` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL,
  `target_weight` decimal(6,2) DEFAULT NULL COMMENT '╪د┘┘ê╪▓┘ ╪د┘┘à╪│╪ز┘ç╪»┘',
  `activity_level` enum('SEDENTARY','LIGHT','MODERATE','ACTIVE','HEAVY') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪ز┘ê┘ë ╪د┘┘╪┤╪د╪╖ ╪د┘┘ê╪╕┘è┘┘è',
  `diseases` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ث┘à╪▒╪د╪╢ ╪د┘┘à╪▓┘à┘╪ر (diabetes,renal,heart,hypertension,gallbladder)',
  `dietary_goal` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ç╪»┘ ╪د┘╪║╪░╪د╪خ┘è',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_patient_health_profile` (`patient_id`),
  CONSTRAINT `fk_php_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_nutrition_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_nutrition_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL,
  `log_date` date DEFAULT NULL,
  `calories` int DEFAULT NULL COMMENT '╪│╪╣╪▒╪د╪ز ╪ص╪▒╪د╪▒┘è╪ر',
  `protein_g` decimal(6,2) DEFAULT NULL COMMENT '╪ذ╪▒┘ê╪ز┘è┘ ╪║╪▒╪د┘à',
  `carbs_g` decimal(6,2) DEFAULT NULL COMMENT '┘â╪▒╪ذ┘ê┘ç┘è╪»╪▒╪د╪ز ╪║╪▒╪د┘à',
  `fat_g` decimal(6,2) DEFAULT NULL COMMENT '╪»┘ç┘ê┘ ╪║╪▒╪د┘à',
  `fiber_g` decimal(6,2) DEFAULT NULL COMMENT '╪ث┘┘è╪د┘ ╪║╪▒╪د┘à',
  `water_l` decimal(4,2) DEFAULT NULL COMMENT '┘à╪د╪ة ┘╪ز╪▒',
  `meals_count` int DEFAULT NULL COMMENT '╪╣╪»╪» ╪د┘┘ê╪ش╪ذ╪د╪ز',
  `fasting_hours` decimal(4,2) DEFAULT NULL COMMENT '╪│╪د╪╣╪د╪ز ╪د┘╪╡┘è╪د┘à ╪د┘┘à╪ز┘é╪╖╪╣',
  `sleep_hours` decimal(4,2) DEFAULT NULL COMMENT '╪│╪د╪╣╪د╪ز ╪د┘┘┘ê┘à',
  `sleep_quality` enum('BAD','FAIR','GOOD','EXCELLENT') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪ش┘ê╪»╪ر ╪د┘┘┘ê┘à',
  `notes` text COLLATE utf8mb4_general_ci,
  `recorded_by` int DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pnl_patient` (`patient_id`),
  CONSTRAINT `fk_pnl_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_portal_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_portal_accounts` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL,
  `email` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `password` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `last_login` datetime DEFAULT NULL,
  `login_attempts` int DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_teeth`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_teeth` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `tooth_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪│┘ ╪د┘┘à┘ê╪ص╪»',
  `tooth_status` enum('EXISTS','MISSING','EXTRACTED','TREATED_ELSEWHERE','FRACTURED','NEEDS_TREATMENT','CROWNED','IMPACTED','ROOT_CANAL_TREATED') COLLATE utf8mb4_general_ci DEFAULT 'EXISTS',
  `extraction_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪«┘╪╣ ╪ح┘ ┘ê╪ش╪»',
  `eruption_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ذ╪▓┘ê╪║',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ╪╣╪د┘à╪ر ╪╣┘┘ë ╪د┘╪│┘',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `initial_status` enum('EXISTS','MISSING','EXTRACTED','TREATED_ELSEWHERE','FRACTURED','NEEDS_TREATMENT','CROWNED','IMPACTED','ROOT_CANAL_TREATED') COLLATE utf8mb4_general_ci DEFAULT 'EXISTS',
  `treated_elsewhere_notes` text COLLATE utf8mb4_general_ci,
  `initial_recorded_at` timestamp NULL DEFAULT NULL,
  `last_modified_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_patient_tooth` (`patient_id`,`tooth_id`),
  KEY `fk_patient_teeth_patient` (`patient_id`),
  KEY `fk_patient_teeth_tooth` (`tooth_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_visits`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_visits` (
  `id` int NOT NULL AUTO_INCREMENT,
  `visit_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪▓┘è╪د╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `department_id` int DEFAULT NULL,
  `appointment_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪╣╪» ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `visit_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪▓┘è╪د╪▒╪ر',
  `checkin_time` datetime DEFAULT NULL COMMENT '┘ê┘é╪ز ╪ز╪│╪ش┘è┘ ╪د┘┘ê╪╡┘ê┘',
  `checkout_time` datetime DEFAULT NULL COMMENT '┘ê┘é╪ز ╪د┘┘à╪║╪د╪»╪▒╪ر',
  `visit_type` enum('APPOINTMENT','WALK_IN','FOLLOW_UP') COLLATE utf8mb4_general_ci DEFAULT 'APPOINTMENT' COMMENT '┘┘ê╪╣ ╪د┘╪▓┘è╪د╪▒╪ر',
  `status` enum('CHECKED_IN','IN_PROGRESS','COMPLETED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'CHECKED_IN' COMMENT '╪ص╪د┘╪ر ╪د┘╪▓┘è╪د╪▒╪ر',
  `chief_complaint` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪┤┘â┘ê┘ë ╪د┘╪▒╪خ┘è╪│┘è╪ر',
  `diagnosis` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ز╪┤╪«┘è╪╡',
  `treatment_plan` text COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘╪╣┘╪د╪ش',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `has_followup_procedures` tinyint(1) NOT NULL DEFAULT '0' COMMENT '┘è╪ص╪ز┘ê┘è ╪╣┘┘ë ╪ح╪ش╪▒╪د╪ة╪د╪ز ╪ز╪ص╪ز╪د╪ش ┘à╪ز╪د╪ذ╪╣╪ر',
  `followup_created_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ح┘╪┤╪د╪ة ╪د┘┘à╪ز╪د╪ذ╪╣╪د╪ز',
  `followup_processed` tinyint(1) NOT NULL DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à╪ز ┘à╪╣╪د┘╪ش╪ر ╪د┘┘à╪ز╪د╪ذ╪╣╪د╪ز',
  `referred_to_department_id` int DEFAULT NULL COMMENT '╪د┘┘é╪│┘à ╪د┘┘à╪ص┘ê┘ّ┘ ╪ح┘┘è┘ç',
  `referred_to_doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ ╪د┘┘à╪ص┘ê┘ّ┘ ╪ح┘┘è┘ç',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `treatment_plan_item_id` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_visits_patient` (`patient_id`),
  KEY `fk_visits_doctor` (`doctor_id`),
  KEY `fk_visits_department` (`department_id`),
  KEY `fk_visits_appointment` (`appointment_id`),
  KEY `idx_has_followup` (`has_followup_procedures`),
  KEY `idx_followup_processed` (`followup_processed`),
  KEY `idx_referred_to_doctor_id` (`referred_to_doctor_id`),
  KEY `idx_referred_to_department_id` (`referred_to_department_id`),
  KEY `idx_pv_doc_del` (`doctor_id`,`deleted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=10095 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_vitals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_vitals` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL,
  `recorded_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `systolic` int DEFAULT NULL,
  `diastolic` int DEFAULT NULL,
  `pulse` int DEFAULT NULL,
  `temperature` decimal(4,1) DEFAULT NULL,
  `weight` decimal(6,2) DEFAULT NULL,
  `height` decimal(5,2) DEFAULT NULL,
  `respiratory_rate` int DEFAULT NULL,
  `oxygen_saturation` int DEFAULT NULL,
  `notes` text COLLATE utf8mb4_general_ci,
  `recorded_by` int DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient` (`patient_id`),
  CONSTRAINT `patient_vitals_ibfk_1` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patient_wellness_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patient_wellness_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int NOT NULL,
  `log_date` date DEFAULT NULL,
  `hunger_level` int DEFAULT NULL COMMENT '┘à╪│╪ز┘ê┘ë ╪د┘╪ش┘ê╪╣ 1-10',
  `satiety_level` int DEFAULT NULL COMMENT '┘à╪│╪ز┘ê┘ë ╪د┘╪┤╪ذ╪╣ 1-10',
  `sugar_cravings` int DEFAULT NULL COMMENT '╪د┘╪▒╪║╪ذ╪ر ╪ذ╪د┘╪│┘â╪▒┘è╪د╪ز 1-10',
  `energy_level` int DEFAULT NULL COMMENT '╪د┘╪╖╪د┘é╪ر ┘ê╪د┘╪ز╪▒┘â┘è╪▓ 1-10',
  `stress_level` int DEFAULT NULL COMMENT '┘à╪│╪ز┘ê┘ë ╪د┘╪ز┘ê╪ز╪▒ 1-10',
  `adherence_pct` int DEFAULT NULL COMMENT '╪د┘╪د┘╪ز╪▓╪د┘à ╪ذ╪د┘╪«╪╖╪ر %',
  `digestion_notes` text COLLATE utf8mb4_general_ci COMMENT '┘à╪┤╪د┘â┘ ╪د┘┘ç╪╢┘à',
  `menstrual_changes` text COLLATE utf8mb4_general_ci COMMENT '╪ز╪║┘è╪▒╪د╪ز ╪د┘╪»┘ê╪▒╪ر ╪د┘╪┤┘ç╪▒┘è╪ر',
  `urine_color` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê┘ ╪د┘╪ذ┘ê┘',
  `notes` text COLLATE utf8mb4_general_ci,
  `recorded_by` int DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pwl_patient` (`patient_id`),
  CONSTRAINT `fk_pwl_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `patients`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `patients` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ┘à┘┘ ╪د┘┘à╪▒┘è╪╢',
  `patient_image` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪د╪▒ ╪╡┘ê╪▒╪ر ╪د┘┘à╪▒┘è╪╢',
  `first_name` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘╪ث┘ê┘',
  `father_name` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ث╪ذ',
  `last_name` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪╣╪د╪خ┘╪ر',
  `image_updated_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ز╪ص╪»┘è╪س ╪د┘╪╡┘ê╪▒╪ر',
  `national_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘ç┘ê┘è╪ر ╪د┘┘ê╪╖┘┘è╪ر',
  `date_of_birth` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à┘è┘╪د╪»',
  `gender` enum('MALE','FEMALE') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ش┘╪│',
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘╪╡┘è┘╪ر ╪د┘╪»┘à',
  `phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘ç╪د╪ز┘',
  `mobile` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪ص┘à┘ê┘',
  `telegram_chat_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ┘à╪ص╪د╪»╪س╪ر ╪ز┘┘è╪ش╪▒╪د┘à ┘┘╪ز╪░┘â┘è╪▒╪د╪ز',
  `email` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ذ╪▒┘è╪» ╪د┘╪ح┘┘â╪ز╪▒┘ê┘┘è',
  `address` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪╣┘┘ê╪د┘',
  `city` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪»┘è┘╪ر',
  `emergency_contact_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪ش┘ç╪ر ╪د┘╪د╪ز╪╡╪د┘ ╪د┘╪╖╪د╪▒╪خ╪ر',
  `emergency_contact_phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç╪د╪ز┘ ╪ش┘ç╪ر ╪د┘╪د╪ز╪╡╪د┘ ╪د┘╪╖╪د╪▒╪خ╪ر',
  `medical_history` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪│╪ش┘ ╪د┘╪╖╪ذ┘è ╪د┘╪╣╪د┘à',
  `allergies` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ص╪│╪د╪│┘è╪د╪ز ╪د┘┘à╪╣╪▒┘ê┘╪ر',
  `current_medications` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ث╪»┘ê┘è╪ر ╪د┘╪ص╪د┘┘è╪ر',
  `occupation` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à┘ç┘╪ر',
  `marital_status` enum('SINGLE','MARRIED','DIVORCED','WIDOWED') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ص╪د┘╪ر ╪د┘╪د╪ش╪ز┘à╪د╪╣┘è╪ر',
  `status` enum('ACTIVE','INACTIVE','BLOCKED') COLLATE utf8mb4_general_ci DEFAULT 'ACTIVE' COMMENT '╪ص╪د┘╪ر ┘à┘┘ ╪د┘┘à╪▒┘è╪╢',
  `insurance_provider` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à┘é╪»┘à ╪«╪»┘à╪ر ╪د┘╪ز╪ث┘à┘è┘',
  `insurance_number` int DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪ز╪ث┘à┘è┘',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `csv_First_visit` text COLLATE utf8mb4_general_ci COMMENT '┘à╪│╪ز┘ê╪▒╪» ┘à┘ CSV - First_visit',
  `csv_Pic_name` text COLLATE utf8mb4_general_ci COMMENT '┘à╪│╪ز┘ê╪▒╪» ┘à┘ CSV - Pic_name',
  `csv_Doctor` text COLLATE utf8mb4_general_ci COMMENT '┘à╪│╪ز┘ê╪▒╪» ┘à┘ CSV - Doctor',
  `csv_CRM` text COLLATE utf8mb4_general_ci COMMENT '┘à╪│╪ز┘ê╪▒╪» ┘à┘ CSV - CRM',
  `is_active` int NOT NULL DEFAULT '1',
  `preferred_language` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'ar',
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_phone` (`phone`),
  KEY `idx_national_id` (`national_id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_language` (`preferred_language`)
) ENGINE=InnoDB AUTO_INCREMENT=5002 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `payment_methods`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_methods` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `method_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `method_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `method_icon` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪ث┘è┘é┘ê┘╪ر ╪د┘╪╖╪▒┘è┘é╪ر',
  `method_color` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘ê┘ ╪د┘╪╖╪▒┘è┘é╪ر',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `sort_order` int DEFAULT '0' COMMENT '╪ز╪▒╪ز┘è╪ذ ╪د┘╪╣╪▒╪╢',
  `description` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪ح╪╢╪د┘┘è',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `method_code` (`method_code`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `payment_tracking`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_tracking` (
  `id` int NOT NULL AUTO_INCREMENT,
  `salary_payment_id` int NOT NULL,
  `employee_id` int NOT NULL,
  `salary_month` date NOT NULL,
  `payment_method` enum('CASH','BANK_TRANSFER','CHECK','OTHER') COLLATE utf8mb4_general_ci NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `payment_date` date NOT NULL,
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `bank_account` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `bank_reference` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `confirmation_status` enum('PENDING','CONFIRMED','FAILED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `confirmed_by` int DEFAULT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `salary_payment_id` (`salary_payment_id`),
  KEY `employee_id` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `payment_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_types` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `type_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘┘┘ê╪╣',
  `type_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘┘ê╪╣ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `type_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘┘ê╪╣ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `category` enum('INCOMING','OUTGOING') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘╪خ╪ر ╪د┘╪»┘╪╣ (┘ê╪د╪▒╪»/╪╡╪د╪»╪▒)',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `type_code` (`type_code`)
) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payments` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `payment_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪»┘╪╣',
  `payment_type_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ┘┘ê╪╣ ╪د┘╪»┘╪╣',
  `disbursement_id` int DEFAULT NULL,
  `direction` enum('INCOMING','OUTGOING') COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪ز╪ش╪د┘ç ╪د┘╪»┘╪╣ (┘ê╪د╪▒╪»/╪╡╪د╪»╪▒)',
  `source_type` enum('PATIENT','INSURANCE','EMPLOYEE','SUPPLIER','LAB','OTHER','EXPENSE') COLLATE utf8mb4_general_ci DEFAULT NULL,
  `source_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪╡╪»╪▒',
  `destination_type` enum('BANK','CASH','ACCOUNT') COLLATE utf8mb4_general_ci DEFAULT 'CASH' COMMENT '┘┘ê╪╣ ╪د┘┘ê╪ش┘ç╪ر',
  `destination_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘ê╪ش┘ç╪ر',
  `amount` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║',
  `amount_in_usd` decimal(12,4) DEFAULT '0.0000',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `exchange_rate_to_invoice` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `exchange_rate` decimal(10,4) DEFAULT '1.0000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘',
  `amount_in_base_currency` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪ذ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر',
  `amount_in_invoice_currency` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر (┘┘┘à╪▒╪╢┘ë ╪ث┘ê ╪د┘┘à┘ê╪▒╪»┘è┘)',
  `supplier_invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à┘ê╪▒╪» ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر ╪ذ╪»┘╪╣╪ر ╪╡╪د╪»╪▒ (SUPPLIER)',
  `receivable_id` int DEFAULT NULL,
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر (┘┘┘à┘ê╪▒╪»┘è┘/╪د┘┘à╪«╪د╪ذ╪▒)',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','SHAM_CASH','Syriatel Cash','MTN Cash') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `due_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `bank_name` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `bank_reference` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪▒╪ش╪╣ ╪د┘╪ذ┘┘â┘è',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_bank` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪ذ┘┘â ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','FAILED','REFUNDED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `attachment_path` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪د╪▒ ╪د┘┘à╪▒┘┘é (╪╡┘ê╪▒╪ر ┘╪د╪ز┘ê╪▒╪ر/╪ح┘è╪╡╪د┘)',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `beneficiary` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `cost_center_id` int DEFAULT NULL,
  `tax_rate` decimal(5,2) DEFAULT NULL,
  `tax_amount` decimal(12,4) DEFAULT NULL,
  `bank_account` varchar(60) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approval_status` enum('DRAFT','PENDING_APPROVAL','APPROVED','REJECTED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'APPROVED',
  `requested_by` int DEFAULT NULL,
  `approved_by` int DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_number` (`payment_number`),
  KEY `idx_payment_type` (`payment_type_id`),
  KEY `idx_source` (`source_type`,`source_id`),
  KEY `idx_invoice` (`invoice_id`),
  KEY `idx_payment_date` (`payment_date`),
  KEY `idx_status` (`status`),
  KEY `idx_direction` (`direction`),
  KEY `idx_payment_method` (`payment_method`),
  KEY `idx_deleted_at` (`deleted_at`),
  KEY `fk_payments_lab` (`source_id`),
  KEY `fk_payments_updated_by` (`updated_by`),
  KEY `fk_payments_deleted_by` (`deleted_by`),
  KEY `idx_payments_supplier_inv` (`supplier_invoice_id`),
  KEY `idx_receivable_id` (`receivable_id`),
  KEY `idx_destination_id` (`destination_id`),
  CONSTRAINT `fk_payments_receivable` FOREIGN KEY (`receivable_id`) REFERENCES `receivables` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=7365 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pending_chat_ids`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pending_chat_ids` (
  `id` int NOT NULL AUTO_INCREMENT,
  `chat_id` bigint NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_chat_id` (`chat_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=526 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `prescription_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `prescription_items` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `prescription_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘ê╪╡┘╪ر',
  `medication_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪»┘ê╪د╪ة',
  `medication_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪»┘ê╪د╪ة',
  `dosage` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪ش╪▒╪╣╪ر',
  `frequency` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪ز┘â╪▒╪د╪▒',
  `duration` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪»╪ر',
  `route` enum('PO','TOP','IV','IM','SC','PR','SL','INH') COLLATE utf8mb4_general_ci DEFAULT 'PO' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪ز╪╣╪د╪╖┘è',
  `quantity` int DEFAULT '1' COMMENT '╪د┘┘â┘à┘è╪ر',
  `instructions` text COLLATE utf8mb4_general_ci COMMENT '╪ز╪╣┘┘è┘à╪د╪ز ╪«╪د╪╡╪ر',
  `refills` int DEFAULT '0' COMMENT '╪د┘╪ز╪ش╪»┘è╪»╪د╪ز',
  `substitution_allowed` tinyint(1) DEFAULT '1' COMMENT '╪│┘à╪د╪ص ╪د┘╪ذ╪»┘è┘',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  PRIMARY KEY (`id`),
  KEY `prescription_id` (`prescription_id`),
  KEY `medication_id` (`medication_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `prescriptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `prescriptions` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `prescription_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘ê╪╡┘╪ر',
  `medical_record_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪│╪ش┘ ╪د┘╪╖╪ذ┘è',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `prescription_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘ê╪╡┘╪ر',
  `diagnosis` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ز╪┤╪«┘è╪╡ ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `status` enum('ACTIVE','COMPLETED','CANCELLED','EXPIRED') COLLATE utf8mb4_general_ci DEFAULT 'ACTIVE' COMMENT '╪ص╪د┘╪ر ╪د┘┘ê╪╡┘╪ر',
  `expiry_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د┘╪ز┘ç╪د╪ة',
  `dispensed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪╡╪▒┘',
  `dispensed_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪╡╪▒┘',
  `refills_allowed` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪▒╪د╪ز ╪د┘╪ز╪ش╪»┘è╪» ╪د┘┘à╪│┘à┘ê╪ص',
  `refills_used` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪▒╪د╪ز ╪د┘╪ز╪ش╪»┘è╪» ╪د┘┘à╪│╪ز╪«╪»┘à╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  PRIMARY KEY (`id`),
  UNIQUE KEY `prescription_number` (`prescription_number`),
  KEY `patient_id` (`patient_id`),
  KEY `doctor_id` (`doctor_id`),
  KEY `medical_record_id` (`medical_record_id`),
  KEY `fk_prescriptions_created_by` (`created_by`),
  KEY `fk_prescriptions_dispensed_by` (`dispensed_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `procedure_complications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `procedure_complications` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `procedure_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `complication_type` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à╪╢╪د╪╣┘╪ر',
  `severity` enum('MILD','MODERATE','SEVERE','CRITICAL') COLLATE utf8mb4_general_ci DEFAULT 'MILD' COMMENT '╪»╪▒╪ش╪ر ╪د┘╪«╪╖┘ê╪▒╪ر',
  `description` text COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘┘ê╪╡┘',
  `action_taken` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ح╪ش╪▒╪د╪ة ╪د┘┘à╪ز╪«╪░',
  `reported_to` int DEFAULT NULL COMMENT '╪ز┘à ╪د┘╪ح╪ذ┘╪د╪║ ╪ح┘┘ë',
  `reported_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح╪ذ┘╪د╪║',
  `resolved` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪د┘╪ص┘',
  `resolved_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص┘',
  `resolved_by` int DEFAULT NULL COMMENT '╪ز┘à ╪د┘╪ص┘ ╪ذ┘ê╪د╪│╪╖╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`),
  KEY `procedure_id` (`procedure_id`),
  KEY `reported_to` (`reported_to`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `procedure_consents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `procedure_consents` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `procedure_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `consent_type` enum('INFORMED','WRITTEN','VERBAL','EMERGENCY') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à┘ê╪د┘┘é╪ر',
  `consent_form_path` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪د╪▒ ┘┘à┘ê╪░╪ش ╪د┘┘à┘ê╪د┘┘é╪ر',
  `witness_name` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪┤╪د┘ç╪»',
  `witness_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪┤╪د┘ç╪»',
  `relationship` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪╣┘╪د┘é╪ر',
  `risks_explained` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘à╪«╪د╪╖╪▒ ╪د┘┘à┘ê╪╢╪ص╪ر',
  `benefits_explained` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘┘ê╪د╪خ╪» ╪د┘┘à┘ê╪╢╪ص╪ر',
  `alternatives_explained` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ذ╪»╪د╪خ┘ ╪د┘┘à┘ê╪╢╪ص╪ر',
  `patient_understood` tinyint(1) DEFAULT '1' COMMENT '┘ç┘ ┘┘ç┘à ╪د┘┘à╪▒┘è╪╢',
  `consent_date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à┘ê╪د┘┘é╪ر',
  `obtained_by` int NOT NULL COMMENT '╪ز┘à ╪د┘╪ص╪╡┘ê┘ ╪╣┘┘è┘ç╪د ╪ذ┘ê╪د╪│╪╖╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  PRIMARY KEY (`id`),
  KEY `procedure_id` (`procedure_id`),
  KEY `witness_id` (`witness_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `procedure_followups`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `procedure_followups` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `procedure_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `followup_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à╪ز╪د╪ذ╪╣╪ر',
  `followup_type` enum('PHONE','CLINIC','VIDEO','HOME') COLLATE utf8mb4_general_ci DEFAULT 'CLINIC' COMMENT '┘┘ê╪╣ ╪د┘┘à╪ز╪د╪ذ╪╣╪ر',
  `status` enum('SCHEDULED','COMPLETED','MISSED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'SCHEDULED' COMMENT '╪ص╪د┘╪ر ╪د┘┘à╪ز╪د╪ذ╪╣╪ر',
  `findings` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘╪ز╪د╪خ╪ش',
  `recommendations` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪ز┘ê╪╡┘è╪د╪ز',
  `next_followup_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à╪ز╪د╪ذ╪╣╪ر ╪د┘╪ز╪د┘┘è╪ر',
  `completed_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ث┘â┘à┘',
  `completed_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘â┘à╪د┘',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`),
  KEY `procedure_id` (`procedure_id`),
  KEY `completed_by` (`completed_by`),
  KEY `idx_followup_date` (`followup_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `procedure_materials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `procedure_materials` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `procedure_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ح╪ش╪▒╪د╪ة (┘è┘â┘ê┘ ┘╪د╪▒╪║┘ï╪د ┘┘┘┘ê╪د╪ز┘è╪▒ ╪د┘┘à╪ذ╪د╪┤╪▒╪ر)',
  `inventory_item_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╡┘┘ ╪د┘┘à╪«╪▓┘ê┘',
  `quantity` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '╪د┘┘â┘à┘è╪ر ╪د┘┘à╪│╪ز╪«╪»┘à╪ر',
  `unit_cost` decimal(12,4) DEFAULT NULL COMMENT '╪ز┘â┘┘╪ر ╪د┘┘ê╪ص╪»╪ر',
  `total_cost` decimal(12,4) DEFAULT NULL COMMENT '╪د┘╪ز┘â┘┘╪ر ╪د┘╪ح╪ش┘à╪د┘┘è╪ر',
  `batch_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪»┘╪╣╪ر',
  `expiry_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د┘╪ز┘ç╪د╪ة',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `material_name` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘┘à╪د╪»╪ر ╪ث┘ê ╪د┘╪╡┘┘ ┘ê┘é╪ز ╪د┘╪د╪│╪ز┘ç┘╪د┘â',
  `total_price` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '╪د┘┘à╪ذ┘╪║ = ╪د┘┘â┘à┘è╪ر ├ù ╪│╪╣╪▒ ╪د┘┘ê╪ص╪»╪ر',
  `invoice_id` int DEFAULT NULL COMMENT '╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `invoice_item_id` int DEFAULT NULL COMMENT '╪ذ┘╪» ╪د┘┘╪د╪ز┘ê╪▒╪ر (invoice_items)',
  `unit_price` decimal(12,2) NOT NULL DEFAULT '0.00' COMMENT '╪│╪╣╪▒ ┘ê╪ص╪»╪ر ╪د┘┘à╪د╪»╪ر ┘ê┘é╪ز ╪د┘╪د╪│╪ز┘ç┘╪د┘â',
  PRIMARY KEY (`id`),
  KEY `procedure_id` (`procedure_id`),
  KEY `inventory_item_id` (`inventory_item_id`),
  KEY `idx_pm_invoice` (`invoice_id`),
  KEY `idx_pm_invoice_item` (`invoice_item_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `prosthetic_appointments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `prosthetic_appointments` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `lab_request_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪╖┘╪ذ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `appointment_type` enum('IMPRESSION','TRY_IN','DELIVERY','FOLLOW_UP') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à┘ê╪╣╪»',
  `appointment_date` datetime NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à┘ê╪╣╪»',
  `status` enum('SCHEDULED','COMPLETED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'SCHEDULED' COMMENT '╪ص╪د┘╪ر ╪د┘┘à┘ê╪╣╪»',
  `result` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘╪ز┘è╪ش╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  PRIMARY KEY (`id`),
  KEY `lab_request_id` (`lab_request_id`),
  KEY `idx_appointment_date` (`appointment_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `prosthetic_external_labs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `prosthetic_external_labs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `lab_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `lab_name_ar` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `contact_person` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `address` text COLLATE utf8mb4_general_ci,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `prosthetic_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `prosthetic_orders` (
  `id` int NOT NULL,
  `order_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `request_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `request_type` enum('LAB_TEST','PROSTHETIC') COLLATE utf8mb4_general_ci NOT NULL,
  `patient_id` int NOT NULL,
  `visit_id` int DEFAULT NULL,
  `request_source` enum('VISIT_PROCEDURE','PRESCRIPTION','DIRECT') COLLATE utf8mb4_general_ci DEFAULT 'VISIT_PROCEDURE',
  `prescription_id` int DEFAULT NULL,
  `doctor_id` int NOT NULL,
  `lab_id` int NOT NULL,
  `service_type_id` int NOT NULL,
  `request_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `order_date` timestamp NULL DEFAULT NULL,
  `required_date` date DEFAULT NULL,
  `work_description` text COLLATE utf8mb4_general_ci NOT NULL,
  `work_description_ar` text COLLATE utf8mb4_general_ci,
  `tooth_numbers` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `instructions` text COLLATE utf8mb4_general_ci,
  `shade` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `material` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `specifications` longtext COLLATE utf8mb4_general_ci,
  `status` enum('REQUESTED','SENT_TO_LAB','IN_PROGRESS','READY','DELIVERED','RETURNED','APPROVED','REJECTED','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'REQUESTED',
  `priority` enum('LOW','NORMAL','HIGH','URGENT') COLLATE utf8mb4_general_ci DEFAULT 'NORMAL',
  `cost_estimate` decimal(12,4) DEFAULT '0.0000',
  `final_cost` decimal(12,4) DEFAULT '0.0000',
  `selling_price` decimal(12,4) DEFAULT '0.0000',
  `profit_margin` decimal(5,2) DEFAULT '0.00',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD',
  `sent_date` datetime DEFAULT NULL,
  `received_date` datetime DEFAULT NULL,
  `lab_received_date` date DEFAULT NULL,
  `lab_completed_date` date DEFAULT NULL,
  `expected_delivery_date` date DEFAULT NULL,
  `actual_delivery_date` date DEFAULT NULL,
  `billed_at` datetime DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `doctor_notes` text COLLATE utf8mb4_general_ci,
  `lab_notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `received_by` int DEFAULT NULL,
  `is_billed_to_patient` int NOT NULL DEFAULT '0',
  `is_paid_to_lab` int DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `prosthetic_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `prosthetic_types` (
  `id` int NOT NULL AUTO_INCREMENT,
  `type_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `type_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `type_name_ar` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `description` text COLLATE utf8mb4_general_ci,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `purchase_invoice_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_invoice_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `purchase_id` int NOT NULL,
  `item_id` int NOT NULL,
  `quantity` int NOT NULL DEFAULT '1',
  `unit_cost` decimal(12,4) NOT NULL,
  `total_cost` decimal(12,4) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `purchase_id` (`purchase_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `purchase_invoices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_invoices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `supplier_id` int NOT NULL,
  `purchase_date` date NOT NULL,
  `subtotal` decimal(12,4) DEFAULT '0.0000',
  `tax_amount` decimal(12,4) DEFAULT '0.0000',
  `discount_amount` decimal(12,4) DEFAULT '0.0000',
  `total_amount` decimal(12,4) DEFAULT '0.0000',
  `payment_method` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `payment_status` varchar(50) COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `receipts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `receipts` (
  `id` int NOT NULL AUTO_INCREMENT,
  `invoice_id` int NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `receipt_method` enum('CASH','BANK_TRANSFER','CREDIT_CARD','CHEQUE','INSURANCE') COLLATE utf8mb4_general_ci NOT NULL,
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `receipt_date` date NOT NULL,
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` datetime NOT NULL,
  `created_by` int NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` int NOT NULL DEFAULT '0',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_invoice_id` (`invoice_id`),
  KEY `idx_receipt_date` (`receipt_date`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `receivables`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `receivables` (
  `id` int NOT NULL AUTO_INCREMENT,
  `receipt_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪ح┘è╪╡╪د┘',
  `batch_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪ص╪▒┘â╪ر ╪د┘┘ê╪د╪ص╪»╪ر ┘è╪▒╪ذ╪╖ ╪│┘╪»╪د╪ز ┘┘╪│ ╪╣┘à┘┘è╪ر ╪د┘╪ز┘ê╪▓┘è╪╣',
  `receivables_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖╪ر',
  `payment_id` int DEFAULT NULL,
  `disbursement_id` int DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `invoice_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `patient_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪▒┘è╪╢',
  `doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ/┘à┘┘╪░ ╪د┘╪ح╪ش╪▒╪د╪ة',
  `amount_paid` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣ (╪ذ╪د┘╪╣┘à┘╪ر ╪د┘┘à╪»┘┘ê╪╣╪ر)',
  `paid_currency` varchar(10) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'USD' COMMENT '╪╣┘à┘╪ر ╪د┘╪»┘╪╣',
  `exchange_rate` decimal(10,6) DEFAULT '1.000000' COMMENT '╪│╪╣╪▒ ╪د┘╪╡╪▒┘ ┘à┘ ╪╣┘à┘╪ر ╪د┘╪»┘╪╣ ╪ح┘┘ë ╪╣┘à┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `amount_in_usd` decimal(12,4) NOT NULL COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ص┘ê┘ ╪ح┘┘ë ╪د┘╪╣┘à┘╪ر ╪د┘╪ث╪│╪د╪│┘è╪ر (USD)',
  `amount_in_invoice_currency` decimal(10,2) DEFAULT NULL,
  `target_currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_type` enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE','ExADV') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PAYMENT',
  `payment_method` enum('CASH','CREDIT_CARD','BANK_TRANSFER','CHECK','MOBILE_WALLET','INSTALLMENT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `method_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `payment_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `reference_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ش╪╣ (╪▒┘é┘à ╪د┘╪╣┘à┘┘è╪ر/╪د┘╪┤┘è┘â/╪د┘╪ز╪ص┘ê┘è┘)',
  `advance_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘ç┘ê┘è╪ر ╪د┘╪»┘╪╣╪ر ╪ز╪ص╪ز ╪د┘╪ص╪│╪د╪ذ (ADV-...)',
  `bank_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘╪ذ┘┘â (┘┘╪ز╪ص┘ê┘è┘╪د╪ز)',
  `check_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪┤┘è┘â',
  `check_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪┤┘è┘â',
  `status` enum('PENDING','COMPLETED','CANCELLED','REFUNDED') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'COMPLETED' COMMENT '╪ص╪د┘╪ر ╪د┘╪»┘╪╣',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `remaining_after_payment` decimal(12,4) DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è ╪ذ╪╣╪» ┘ç╪░┘ç ╪د┘╪»┘╪╣╪ر',
  `is_fully_paid` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ث╪╡╪ذ╪ص╪ز ╪د┘┘╪د╪ز┘ê╪▒╪ر ┘à╪»┘┘ê╪╣╪ر ╪ذ╪د┘┘â╪د┘à┘',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `printed_at` datetime DEFAULT NULL,
  `printed_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘',
  PRIMARY KEY (`id`),
  UNIQUE KEY `receipt_number` (`receipt_number`),
  KEY `idx_invoice_id` (`invoice_id`),
  KEY `idx_patient_id` (`patient_id`),
  KEY `idx_payment_date` (`payment_date`),
  KEY `idx_status` (`status`),
  KEY `idx_paid_currency` (`paid_currency`),
  KEY `idx_method_id` (`method_id`),
  KEY `idx_exchange_rate` (`exchange_rate`),
  KEY `idx_deleted_at` (`deleted_at`),
  KEY `idx_payment_id` (`payment_id`),
  KEY `idx_batch_id` (`batch_id`),
  KEY `idx_receivables_doctor` (`doctor_id`),
  KEY `idx_rec_paydate_type` (`payment_date`,`transaction_type`),
  KEY `idx_rec_st_del` (`status`,`deleted_at`),
  KEY `idx_printed_at` (`printed_at`)
) ENGINE=InnoDB AUTO_INCREMENT=8174 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `reminder_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `reminder_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `appointment_id` int NOT NULL,
  `recipient_type` enum('DOCTOR','PATIENT','TECHNICIAN') COLLATE utf8mb4_general_ci NOT NULL,
  `recipient_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `recipient_phone` varchar(20) COLLATE utf8mb4_general_ci NOT NULL,
  `message` text COLLATE utf8mb4_general_ci NOT NULL,
  `status` enum('SENT','FAILED','PENDING') COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `response` text COLLATE utf8mb4_general_ci,
  `sent_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `appointment_date` date DEFAULT NULL,
  `appointment_time` time DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_appointment` (`appointment_id`),
  KEY `idx_sent_at` (`sent_at`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=264 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `role_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_permissions` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘╪╡┘╪د╪ص┘è╪ر',
  `role_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪»┘ê╪▒',
  `module_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘ê╪ص╪»╪ر',
  `allow_view` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪╣╪▒╪╢',
  `allow_add` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ح╪╢╪د┘╪ر',
  `allow_edit` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ز╪╣╪»┘è┘',
  `allow_delete` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ص╪░┘',
  `allow_export` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ز╪╡╪»┘è╪▒',
  `allow_print` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪╖╪ذ╪د╪╣╪ر',
  `statistics` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ح╪ص╪╡╪د╪خ┘è╪د╪ز',
  `manage` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ح╪»╪د╪▒╪ر',
  `cancel` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ح┘╪║╪د╪ة',
  `allow_approve` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘┘à┘ê╪د┘┘é╪ر',
  `allow_verify` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ز╪ص┘é┘é',
  `sort_order` int DEFAULT '0' COMMENT '╪ز╪▒╪ز┘è╪ذ ╪د┘╪╣╪▒╪╢',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_role_module` (`role_id`,`module_id`),
  KEY `module_id` (`module_id`)
) ENGINE=InnoDB AUTO_INCREMENT=901 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `roles` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘╪»┘ê╪▒',
  `role_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪»┘ê╪▒ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `role_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪»┘ê╪▒ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `role_key` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘à┘╪ز╪د╪ص ╪د┘╪»┘ê╪▒ ╪د┘╪ذ╪▒┘à╪ش┘è',
  `description` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪د┘╪»┘ê╪▒',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪د┘╪»┘ê╪▒ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `is_system` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘ê ╪»┘ê╪▒ ┘╪╕╪د┘à┘è ┘╪د ┘è┘à┘â┘ ╪ص╪░┘┘ç',
  `is_active` int NOT NULL DEFAULT '1',
  `priority_level` int DEFAULT '0' COMMENT '┘à╪│╪ز┘ê┘ë ╪د┘╪ث┘ê┘┘ê┘è╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `role_key` (`role_key`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `salaries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `salaries` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `payment_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪»┘╪╣ ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `employee_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪╕┘',
  `salary_month` date NOT NULL COMMENT '╪┤┘ç╪▒ ╪د┘╪▒╪د╪ز╪ذ',
  `base_salary` decimal(12,2) DEFAULT '0.00' COMMENT '╪د┘╪▒╪د╪ز╪ذ ╪د┘╪ث╪│╪د╪│┘è',
  `commission_amount` decimal(12,2) DEFAULT '0.00' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╣┘à┘ê┘╪ر',
  `bonus_amount` decimal(12,2) DEFAULT '0.00' COMMENT '┘à╪ذ┘╪║ ╪د┘┘à┘â╪د┘╪ث╪ر',
  `overtime_hours` decimal(5,2) DEFAULT '0.00' COMMENT '╪│╪د╪╣╪د╪ز ╪ح╪╢╪د┘┘è╪ر',
  `overtime_amount` decimal(12,2) DEFAULT '0.00' COMMENT '┘à╪ذ┘╪║ ╪د┘╪│╪د╪╣╪د╪ز ╪د┘╪ح╪╢╪د┘┘è╪ر',
  `deductions` decimal(12,2) DEFAULT '0.00' COMMENT '╪د┘╪«╪╡┘ê┘à╪د╪ز',
  `net_salary` decimal(12,2) NOT NULL COMMENT '╪╡╪د┘┘è ╪د┘╪▒╪د╪ز╪ذ',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `payment_id` (`payment_id`),
  KEY `employee_id` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `salary_allowances`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `salary_allowances` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `allowance_type` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `description` text COLLATE utf8mb4_general_ci,
  `effective_from` date NOT NULL,
  `effective_to` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `salary_deductions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `salary_deductions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `deduction_type` enum('ABSENCE','LATE','LOAN','TAX','INSURANCE','OTHER') COLLATE utf8mb4_general_ci NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `description` text COLLATE utf8mb4_general_ci,
  `effective_from` date NOT NULL,
  `effective_to` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `salary_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `salary_payments` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `payment_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪│╪»╪د╪»',
  `employee_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪╕┘',
  `disbursement_id` int DEFAULT NULL,
  `salary_month` date NOT NULL COMMENT '╪د┘╪┤┘ç╪▒ (╪ث┘ê┘ ┘è┘ê┘à ┘┘è ╪د┘╪┤┘ç╪▒)',
  `base_salary` decimal(12,2) DEFAULT '0.00' COMMENT '╪د┘╪▒╪د╪ز╪ذ ╪د┘╪ث╪│╪د╪│┘è',
  `hourly_amount` decimal(12,2) DEFAULT '0.00' COMMENT '┘à╪ذ┘╪║ ╪د┘╪│╪د╪╣╪د╪ز',
  `total_hours` decimal(5,2) DEFAULT '0.00' COMMENT '╪ح╪ش┘à╪د┘┘è ╪د┘╪│╪د╪╣╪د╪ز',
  `commission_amount` decimal(12,2) DEFAULT '0.00' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╣┘à┘ê┘╪ر',
  `bonus_amount` decimal(12,2) DEFAULT '0.00' COMMENT '┘à╪ذ┘╪║ ╪د┘┘à┘â╪د┘╪ث╪ر',
  `overtime_hours` decimal(5,2) DEFAULT '0.00',
  `overtime_amount` decimal(12,2) DEFAULT '0.00',
  `deductions` decimal(12,2) DEFAULT '0.00' COMMENT '╪د┘╪«╪╡┘ê┘à╪د╪ز',
  `net_salary` decimal(12,2) DEFAULT '0.00' COMMENT '╪╡╪د┘┘è ╪د┘╪▒╪د╪ز╪ذ',
  `paid_amount` decimal(12,2) DEFAULT '0.00',
  `payment_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪»┘╪╣',
  `payment_method` enum('CASH','BANK_TRANSFER','CHECK') COLLATE utf8mb4_general_ci DEFAULT 'CASH' COMMENT '╪╖╪▒┘è┘é╪ر ╪د┘╪»┘╪╣',
  `bank_reference` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪▒╪ش╪╣ ╪د┘╪ذ┘┘â┘è',
  `status` enum('PENDING','APPROVED','PARTIAL','PAID','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `approved_by` int DEFAULT NULL COMMENT '┘ê╪د┘┘é ╪ذ┘ê╪د╪│╪╖╪ر',
  `approved_at` datetime DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à┘ê╪د┘┘é╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_number` (`payment_number`),
  KEY `employee_id` (`employee_id`),
  KEY `idx_salary_month` (`salary_month`),
  KEY `approved_by` (`approved_by`),
  KEY `idx_employee_month` (`employee_id`,`salary_month`),
  KEY `idx_status_month` (`status`,`salary_month`)
) ENGINE=InnoDB AUTO_INCREMENT=182 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `salary_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `salary_settings` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `setting_key` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘à┘╪ز╪د╪ص ╪د┘╪ح╪╣╪»╪د╪»',
  `setting_value` text COLLATE utf8mb4_general_ci COMMENT '┘é┘è┘à╪ر ╪د┘╪ح╪╣╪»╪د╪»',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB AUTO_INCREMENT=25 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `salary_systems`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `salary_systems` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `system_name` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘╪╕╪د┘à ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `system_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘╪╕╪د┘à ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `system_type` enum('FIXED','HOURLY','PERCENTAGE','FIXED_PERCENTAGE','PERFORMANCE','HOURLY_PERCENTAGE') COLLATE utf8mb4_general_ci NOT NULL,
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `serial_number_sequence`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `serial_number_sequence` (
  `id` int NOT NULL AUTO_INCREMENT,
  `seq_table` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `year` year NOT NULL,
  `last_number` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_seq_table_year` (`seq_table`,`year`)
) ENGINE=InnoDB AUTO_INCREMENT=4550 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `service_materials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `service_materials` (
  `id` int NOT NULL AUTO_INCREMENT,
  `service_id` int NOT NULL,
  `material_name` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `material_name_ar` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `material_type` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'CONSUMABLE / OTHER',
  `inventory_item_id` int DEFAULT NULL,
  `quantity` decimal(10,2) NOT NULL DEFAULT '1.00',
  `unit_price` decimal(12,2) NOT NULL DEFAULT '0.00',
  `total_price` decimal(12,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `service_id` (`service_id`),
  KEY `inventory_item_id` (`inventory_item_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `services`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `services` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `service_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘╪«╪»┘à╪ر',
  `service_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪«╪»┘à╪ر ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `service_name_ar` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪«╪»┘à╪ر ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `description` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '╪د┘┘ê╪╡┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `department_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘é╪│┘à',
  `service_category` enum('CONSULTATION','PROCEDURE','TEST','TREATMENT','LAB') COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪ز╪╡┘┘è┘ ╪د┘╪«╪»┘à╪ر',
  `service_icon_code` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪ث┘è┘é┘ê┘╪ر ╪د┘╪«╪»┘à╪ر (┘à╪س┘ fa-tooth)',
  `service_icon_color` varchar(20) COLLATE utf8mb4_general_ci DEFAULT '#667eea' COMMENT '┘┘ê┘ ╪د┘╪ث┘è┘é┘ê┘╪ر ╪د┘╪د┘╪ز╪▒╪د╪╢┘è',
  `price` decimal(10,2) NOT NULL COMMENT '╪د┘╪│╪╣╪▒',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `procedure_duration` int NOT NULL DEFAULT '15' COMMENT '┘à╪»╪ر ╪د┘╪ح╪ش╪▒╪د╪ة',
  `recovery_interval` int NOT NULL DEFAULT '5' COMMENT '┘╪ز╪▒╪ر ╪د┘╪ز╪╣╪د┘┘è',
  `requires_followup` tinyint(1) NOT NULL DEFAULT '0' COMMENT '┘ç┘ ╪ز╪ص╪ز╪د╪ش ╪د┘╪«╪»┘à╪ر ╪ح┘┘ë ┘à╪ز╪د╪ذ╪╣╪ر',
  `followup_days` int DEFAULT NULL COMMENT '╪╣╪»╪» ╪د┘╪ث┘è╪د┘à ┘┘┘à╪▒╪د╪ش╪╣╪ر ╪ذ╪╣╪» ╪د┘╪«╪»┘à╪ر',
  `reminder_days` int DEFAULT NULL COMMENT '╪╣╪»╪» ╪د┘╪ث┘è╪د┘à ┘╪ح╪▒╪│╪د┘ ╪ز╪░┘â┘è╪▒ ┘é╪ذ┘ ╪د┘┘à╪▒╪د╪ش╪╣╪ر',
  `auto_schedule` tinyint(1) NOT NULL DEFAULT '1' COMMENT '╪ش╪»┘ê┘╪ر ┘à┘ê╪╣╪» ╪ز┘┘é╪د╪خ┘è╪د┘ï',
  `followup_template` text COLLATE utf8mb4_general_ci COMMENT '┘┘à┘ê╪░╪ش ╪▒╪│╪د┘╪ر ╪د┘╪ز╪░┘â┘è╪▒',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `duration_minutes` int NOT NULL DEFAULT '5',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=283 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sessions` (
  `id` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `ip_address` varchar(45) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `user_agent` text COLLATE utf8mb4_general_ci,
  `payload` longtext COLLATE utf8mb4_general_ci NOT NULL,
  `last_activity` int NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `shifts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `shifts` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘┘╪ز╪▒╪ر',
  `shift_name` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘╪ز╪▒╪ر ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `shift_name_ar` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘╪ز╪▒╪ر ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `start_time` time NOT NULL COMMENT '┘ê┘é╪ز ╪د┘╪ذ╪»╪د┘è╪ر',
  `end_time` time NOT NULL COMMENT '┘ê┘é╪ز ╪د┘┘┘ç╪د┘è╪ر',
  `description` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪د┘┘╪ز╪▒╪ر',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `overnight` tinyint(1) DEFAULT '0',
  `color` varchar(7) COLLATE utf8mb4_general_ci DEFAULT '#6c757d',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `styles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `styles` (
  `id` int NOT NULL AUTO_INCREMENT,
  `style_key` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `style_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `css_variables` text COLLATE utf8mb4_general_ci NOT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `sort_order` int DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `style_key` (`style_key`)
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `supplier_invoice_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `supplier_invoice_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `supplier_invoice_id` int NOT NULL,
  `item_description` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `item_description_ar` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` int NOT NULL DEFAULT '1',
  `unit_price` decimal(12,4) NOT NULL,
  `total_price` decimal(12,4) NOT NULL,
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `supplier_invoice_id` (`supplier_invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `supplier_invoices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `supplier_invoices` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `invoice_number` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `supplier_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪▒╪»/╪د┘┘à╪«╪ذ╪▒',
  `supplier_type` enum('LAB','MATERIAL','EQUIPMENT','SERVICE','OTHER') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à┘ê╪▒╪»',
  `invoice_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `due_date` date NOT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪د╪│╪ز╪ص┘é╪د┘é',
  `subtotal` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ش┘à┘ê╪╣ ╪د┘╪ش╪▓╪خ┘è',
  `tax_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪╢╪▒┘è╪ذ╪ر',
  `discount_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '┘à╪ذ┘╪║ ╪د┘╪«╪╡┘à',
  `total_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `paid_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪»┘┘ê╪╣',
  `remaining_amount` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘┘à╪ذ┘╪║ ╪د┘┘à╪ز╪ذ┘é┘è',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `status` enum('DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED') COLLATE utf8mb4_general_ci DEFAULT 'ISSUED' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `attachment_path` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪د╪▒ ╪د┘┘à╪▒┘┘é',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `invoice_number` (`invoice_number`),
  KEY `supplier_id` (`supplier_id`),
  KEY `idx_due_date` (`due_date`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `suppliers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suppliers` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `supplier_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘┘à┘ê╪▒╪»',
  `supplier_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à┘ê╪▒╪»',
  `supplier_name_ar` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د╪│┘à ╪د┘┘à┘ê╪▒╪» ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `supplier_type` enum('LAB','MATERIAL','EQUIPMENT','SERVICE','OTHER') COLLATE utf8mb4_general_ci DEFAULT 'OTHER' COMMENT '┘┘ê╪╣ ╪د┘┘à┘ê╪▒╪»',
  `contact_person` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪┤╪«╪╡ ╪د┘╪د╪ز╪╡╪د┘',
  `phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘ç╪د╪ز┘',
  `mobile` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘à╪ص┘à┘ê┘',
  `email` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ذ╪▒┘è╪» ╪د┘╪ح┘┘â╪ز╪▒┘ê┘┘è',
  `address` text COLLATE utf8mb4_general_ci COMMENT '╪د┘╪╣┘┘ê╪د┘',
  `tax_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪▒┘é┘à ╪د┘╪╢╪▒┘è╪ذ┘è',
  `account_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪ص╪│╪د╪ذ ╪د┘╪ذ┘┘â┘è',
  `payment_terms` int DEFAULT '30' COMMENT '╪┤╪▒┘ê╪╖ ╪د┘╪»┘╪╣ (╪ث┘è╪د┘à)',
  `credit_limit` decimal(12,2) DEFAULT '0.00' COMMENT '╪ص╪» ╪د┘╪د╪خ╪ز┘à╪د┘',
  `current_balance` decimal(12,2) DEFAULT '0.00' COMMENT '╪د┘╪▒╪╡┘è╪» ╪د┘╪ص╪د┘┘è',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` int DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `supplier_code` (`supplier_code`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `system_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `system_settings` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘╪ح╪╣╪»╪د╪»',
  `setting_key` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘à┘╪ز╪د╪ص ╪د┘╪ح╪╣╪»╪د╪» (┘╪▒┘è╪»)',
  `setting_value` text COLLATE utf8mb4_general_ci COMMENT '┘é┘è┘à╪ر ╪د┘╪ح╪╣╪»╪د╪»',
  `setting_group` varchar(50) COLLATE utf8mb4_general_ci DEFAULT 'general' COMMENT '┘à╪ش┘à┘ê╪╣╪ر ╪د┘╪ح╪╣╪»╪د╪»╪د╪ز',
  `data_type` enum('STRING','INTEGER','BOOLEAN','FLOAT','JSON') COLLATE utf8mb4_general_ci DEFAULT 'STRING' COMMENT '┘┘ê╪╣ ╪د┘╪ذ┘è╪د┘╪د╪ز ┘┘┘é┘è┘à╪ر',
  `description` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ┘┘╪ح╪╣╪»╪د╪»',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int NOT NULL,
  `is_active` int NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`),
  UNIQUE KEY `uk_setting_key` (`setting_key`),
  KEY `idx_setting_group` (`setting_group`)
) ENGINE=InnoDB AUTO_INCREMENT=6135 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `teeth`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `teeth` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘╪»╪د╪«┘┘è ╪د┘┘à┘ê╪ص╪» ┘┘╪│┘',
  `fdi_code` varchar(5) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ FDI (┘à╪س┘ 11, 18, 55, 85)',
  `universal_code` varchar(5) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘à╪▓ Universal (┘à╪س┘ 1, 32, A, T)',
  `palmer_code` varchar(5) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘à╪▓ Palmer (┘à╪س┘ ظ¤ء1, ظ¤A)',
  `name_en` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘┘â╪د┘à┘ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘┘â╪د┘à┘ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `short_name_en` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘┘à╪«╪ز╪╡╪▒ ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `short_name_ar` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘┘à╪«╪ز╪╡╪▒ ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `tooth_type` enum('PERMANENT','DECIDUOUS','SUPERNUMERARY') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'PERMANENT' COMMENT '┘┘ê╪╣ ╪د┘╪│┘',
  `arch` enum('UPPER','LOWER') COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘┘┘â (╪╣┘┘ê┘è/╪│┘┘┘è)',
  `quadrant` tinyint NOT NULL COMMENT '╪د┘╪▒╪ذ╪╣ (1-4 ┘┘╪ث╪│┘╪د┘ ╪د┘╪»╪د╪خ┘à╪ر╪î ┘à╪╣ ╪ح╪┤╪د╪▒╪ر ┘┘╪ذ┘┘è╪ر)',
  `position_number` tinyint NOT NULL COMMENT '╪▒┘é┘à ╪د┘┘à┘ê┘é╪╣ (1-8 ┘┘╪»╪د╪خ┘à╪ر╪î 1-5 ┘┘╪ذ┘┘è╪ر)',
  `display_order` int DEFAULT '0' COMMENT '╪ز╪▒╪ز┘è╪ذ ╪د┘╪╣╪▒╪╢ ┘┘è ╪«╪▒┘è╪╖╪ر ╪د┘╪ث╪│┘╪د┘',
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `fdi_code` (`fdi_code`),
  KEY `idx_tooth_type` (`tooth_type`),
  KEY `idx_arch_quadrant` (`arch`,`quadrant`)
) ENGINE=InnoDB AUTO_INCREMENT=53 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `telegram_commands`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `telegram_commands` (
  `id` int NOT NULL AUTO_INCREMENT,
  `command_key` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `parent_key` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘┘à┘╪د╪ز┘è╪ص ╪د┘┘é┘ê╪د╪خ┘à ╪د┘┘╪▒╪╣┘è╪ر',
  `label_ar` varchar(200) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘┘╪╡ ╪د┘╪╕╪د┘ç╪▒ ╪╣┘┘ë ╪د┘╪▓╪▒',
  `role_type` enum('PATIENT','MEDICAL','EMPLOYEE','ALL','ACCOUNTANT') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'ALL',
  `sort_order` int NOT NULL DEFAULT '0' COMMENT '╪ز╪▒╪ز┘è╪ذ ╪د┘╪╣╪▒╪╢',
  `callback_data` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘╪ذ┘è╪د┘╪د╪ز ╪د┘┘à╪▒╪│┘╪ر ┘à╪╣ ╪د┘┘ callback',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `command_key` (`command_key`),
  KEY `idx_role_active` (`role_type`,`is_active`,`sort_order`)
) ENGINE=InnoDB AUTO_INCREMENT=45 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `temp_attendance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `temp_attendance` (
  `id` int NOT NULL AUTO_INCREMENT,
  `device_user_id` varchar(20) COLLATE utf8mb4_general_ci NOT NULL,
  `attendance_datetime` datetime NOT NULL,
  `attendance_date` date GENERATED ALWAYS AS (cast(`attendance_datetime` as date)) STORED,
  `status` varchar(20) COLLATE utf8mb4_general_ci DEFAULT '',
  `device_id` int DEFAULT NULL,
  `is_edited` tinyint(1) DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_device_user_date` (`device_user_id`,`attendance_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `theme_element_styles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `theme_element_styles` (
  `id` int NOT NULL AUTO_INCREMENT,
  `style_key` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘à┘╪ز╪د╪ص ╪د┘╪س┘è┘à ┘à┘ ╪ش╪»┘ê┘ styles',
  `element_key` varchar(80) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘à╪╣╪▒┘ّ┘ ╪د┘╪╣┘╪╡╪▒ ┘┘è ┘┘à┘ê╪░╪ش ╪د┘┘à╪╣╪د┘è┘╪ر',
  `label` varchar(150) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '╪د╪│┘à ╪د┘╪╣┘╪╡╪▒ ┘┘╪╣╪▒╪╢',
  `props_light` text COLLATE utf8mb4_general_ci NOT NULL COMMENT 'JSON: ╪«╪╡╪د╪خ╪╡ ╪د┘┘ê╪╢╪╣ ╪د┘┘┘ç╪د╪▒┘è ╪د┘┘à╪«╪╡╪╡╪ر',
  `props_dark` text COLLATE utf8mb4_general_ci NOT NULL COMMENT 'JSON: ╪«╪╡╪د╪خ╪╡ ╪د┘┘ê╪╢╪╣ ╪د┘┘┘è┘┘è ╪د┘┘à╪«╪╡╪╡╪ر',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_theme_element` (`style_key`,`element_key`),
  KEY `idx_style_key` (`style_key`)
) ENGINE=InnoDB AUTO_INCREMENT=24 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tooth_condition_history`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tooth_condition_history` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_tooth_id` int NOT NULL,
  `assessment_date` timestamp NULL DEFAULT NULL,
  `procedure_id` int DEFAULT NULL,
  `condition_before` longtext COLLATE utf8mb4_general_ci,
  `condition_after` longtext COLLATE utf8mb4_general_ci,
  `notes` text COLLATE utf8mb4_general_ci,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient_tooth_id` (`patient_tooth_id`),
  KEY `idx_procedure_id` (`procedure_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tooth_flags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tooth_flags` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_tooth_id` int NOT NULL,
  `flag_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘╪╣┘╪د┘à╪ر (BLEACHED, IMPLANTED, CROWNED, ROOT_CANAL_TREATED, EXTRACTED)',
  `procedure_id` int DEFAULT NULL COMMENT '╪د┘╪ح╪ش╪▒╪د╪ة ╪د┘╪░┘è ╪│╪ذ╪ذ ┘ç╪░┘ç ╪د┘╪╣┘╪د┘à╪ر',
  `set_date` date NOT NULL,
  `is_active` tinyint(1) DEFAULT '1' COMMENT '┘ç┘ ╪د┘╪╣┘╪د┘à╪ر ┘╪د ╪ز╪▓╪د┘ ╪│╪د╪▒┘è╪ر',
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `fk_flags_patient_tooth` (`patient_tooth_id`),
  KEY `fk_flags_procedure` (`procedure_id`),
  KEY `idx_flag_type` (`flag_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tooth_history_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tooth_history_log` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_tooth_id` int NOT NULL,
  `action_type` enum('INITIAL_RECORD','STATUS_CHANGE','PROCEDURE_DONE','FLAG_ADDED','FLAG_REMOVED') COLLATE utf8mb4_general_ci NOT NULL,
  `old_status` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `new_status` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `old_flags` longtext COLLATE utf8mb4_general_ci,
  `new_flags` longtext COLLATE utf8mb4_general_ci,
  `procedure_id` int DEFAULT NULL,
  `notes` text COLLATE utf8mb4_general_ci,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient_tooth_id` (`patient_tooth_id`),
  KEY `idx_action_type` (`action_type`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tooth_numbering_mapping`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tooth_numbering_mapping` (
  `id` int NOT NULL AUTO_INCREMENT,
  `tooth_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪│┘ ╪د┘┘à┘ê╪ص╪»',
  `system_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ┘╪╕╪د┘à ╪د┘╪ز╪▒┘é┘è┘à',
  `display_code` varchar(10) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د┘┘â┘ê╪» ╪د┘┘à╪╣╪▒┘ê╪╢ ╪ص╪│╪ذ ╪د┘┘╪╕╪د┘à',
  `display_name_en` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘┘à╪╣╪▒┘ê╪╢ ╪ص╪│╪ذ ╪د┘┘╪╕╪د┘à ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `display_name_ar` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘┘à╪╣╪▒┘ê╪╢ ╪ص╪│╪ذ ╪د┘┘╪╕╪د┘à ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_tooth_system` (`tooth_id`,`system_id`),
  KEY `fk_mapping_tooth` (`tooth_id`),
  KEY `fk_mapping_system` (`system_id`)
) ENGINE=InnoDB AUTO_INCREMENT=179 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tooth_numbering_systems`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tooth_numbering_systems` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘┘╪╕╪د┘à',
  `system_code` varchar(20) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘┘╪╕╪د┘à (FDI, PALMER, UNIVERSAL)',
  `system_name_en` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘╪╕╪د┘à ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `system_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘╪╕╪د┘à ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `is_default` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ┘ç┘ê ╪د┘┘╪╕╪د┘à ╪د┘╪د┘╪ز╪▒╪د╪╢┘è',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `sort_order` int DEFAULT '0' COMMENT '╪ز╪▒╪ز┘è╪ذ ╪د┘╪╣╪▒╪╢',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `system_code` (`system_code`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tooth_permanent_flags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tooth_permanent_flags` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_tooth_id` int NOT NULL,
  `flag_type` enum('BLEACHED','CROWNED','IMPLANTED','ROOT_CANAL_TREATED','FILLED','VENEER','BRIDGE_ABUTMENT') COLLATE utf8mb4_general_ci NOT NULL,
  `set_date` date NOT NULL,
  `set_by` int DEFAULT NULL,
  `procedure_id` int DEFAULT NULL,
  `notes` text COLLATE utf8mb4_general_ci,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `patient_tooth_id` (`patient_tooth_id`),
  KEY `set_by` (`set_by`),
  KEY `procedure_id` (`procedure_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tooth_surfaces`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tooth_surfaces` (
  `id` int NOT NULL AUTO_INCREMENT,
  `surface_code` varchar(5) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘à╪▓ ╪د┘╪│╪╖╪ص (M, D, B, L, O, I)',
  `surface_name_en` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪│╪╖╪ص ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `surface_name_ar` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘╪│╪╖╪ص ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `description_en` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪د┘╪│╪╖╪ص ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `description_ar` text COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪د┘╪│╪╖╪ص ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `is_active` tinyint(1) DEFAULT '1',
  `sort_order` int DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `surface_code` (`surface_code`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `treatment_materials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `treatment_materials` (
  `id` int NOT NULL AUTO_INCREMENT,
  `material_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `material_name_en` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à╪د╪»╪ر ╪ذ╪د┘╪ح┘╪ش┘┘è╪▓┘è╪ر',
  `material_name_ar` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à╪د╪»╪ر ╪ذ╪د┘╪╣╪▒╪ذ┘è╪ر',
  `category` enum('FILLING','CROWN','IMPLANT','CEMENT','OTHER') COLLATE utf8mb4_general_ci DEFAULT 'OTHER',
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `material_code` (`material_code`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `treatment_plan_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `treatment_plan_attachments` (
  `id` int NOT NULL AUTO_INCREMENT,
  `treatment_plan_id` int NOT NULL,
  `file_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `file_path` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `file_type` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪╡┘è╪║╪ر: PDF, IMAGE, etc',
  `file_size` bigint DEFAULT NULL,
  `attachment_type` enum('CLINICAL_NOTES','IMAGING','LAB_RESULTS','CONSENT_FORM','PROGRESS_NOTES','OTHER') COLLATE utf8mb4_general_ci DEFAULT 'CLINICAL_NOTES',
  `description` text COLLATE utf8mb4_general_ci,
  `uploaded_by` int DEFAULT NULL,
  `uploaded_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_treatment_plan_id` (`treatment_plan_id`),
  CONSTRAINT `fk_tpa_plan` FOREIGN KEY (`treatment_plan_id`) REFERENCES `treatment_plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `treatment_plan_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `treatment_plan_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `plan_id` int NOT NULL,
  `service_id` int NOT NULL COMMENT '╪د┘╪«╪»┘à╪ر ╪د┘┘à╪«╪╖╪╖ ┘┘ç╪د',
  `tooth_id` int DEFAULT NULL COMMENT '╪د┘╪│┘ ╪د┘┘à╪│╪ز┘ç╪»┘',
  `priority` enum('HIGH','MEDIUM','LOW') COLLATE utf8mb4_general_ci DEFAULT 'MEDIUM',
  `sequence_order` int DEFAULT '0' COMMENT '╪ز╪▒╪ز┘è╪ذ ╪د┘╪ح╪ش╪▒╪د╪ة ┘┘è ╪د┘╪«╪╖╪ر',
  `planned_date` date DEFAULT NULL COMMENT '╪د┘╪ز╪د╪▒┘è╪« ╪د┘┘à╪«╪╖╪╖',
  `estimated_cost` decimal(12,4) DEFAULT '0.0000',
  `status` enum('PENDING','IN_PROGRESS','COMPLETED','CANCELLED','POSTPONED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `is_required` tinyint(1) DEFAULT '1' COMMENT '┘ç┘ ┘ç┘ê ╪ح╪ش╪▒╪د╪ة ╪╢╪▒┘ê╪▒┘è',
  `notes` text COLLATE utf8mb4_general_ci,
  `completed_date` date DEFAULT NULL,
  `completed_procedure_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ح╪ش╪▒╪د╪ة ╪د┘┘à┘┘╪░',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `assigned_doctor_id` int DEFAULT NULL,
  `rest_days` int NOT NULL DEFAULT '0',
  `completed_visit_id` int DEFAULT NULL,
  `followup_days` int NOT NULL DEFAULT '7',
  PRIMARY KEY (`id`),
  KEY `fk_plan_items_plan` (`plan_id`),
  KEY `fk_plan_items_service` (`service_id`),
  KEY `fk_plan_items_tooth` (`tooth_id`),
  KEY `fk_plan_items_procedure` (`completed_procedure_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `treatment_plan_phases`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `treatment_plan_phases` (
  `id` int NOT NULL AUTO_INCREMENT,
  `treatment_plan_id` int NOT NULL,
  `phase_number` int DEFAULT '1' COMMENT '╪▒┘é┘à ╪د┘┘à╪▒╪ص┘╪ر',
  `phase_title` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à╪▒╪ص┘╪ر',
  `assigned_doctor_id` int DEFAULT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ ╪د┘┘à╪│╪ج┘ê┘ ╪╣┘ ┘ç╪░┘ç ╪د┘┘à╪▒╪ص┘╪ر',
  `phase_description` longtext COLLATE utf8mb4_general_ci COMMENT '┘ê╪╡┘ ╪د┘┘à╪▒╪ص┘╪ر ╪د┘╪ز┘╪╡┘è┘┘è',
  `priority` int DEFAULT '1' COMMENT '╪ث┘ê┘┘ê┘è╪ر ╪د┘┘à╪▒╪ص┘╪ر',
  `status` enum('PENDING','IN_PROGRESS','COMPLETED','SKIPPED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `planned_start_date` date DEFAULT NULL,
  `planned_end_date` date DEFAULT NULL,
  `actual_start_date` date DEFAULT NULL,
  `actual_end_date` date DEFAULT NULL,
  `procedure_items` longtext COLLATE utf8mb4_general_ci COMMENT 'JSON: ╪د┘╪ح╪ش╪▒╪د╪ة╪د╪ز ╪د┘┘à╪«╪╖╪╖ ┘┘ç╪د',
  `estimated_cost` decimal(15,2) DEFAULT NULL,
  `notes` longtext COLLATE utf8mb4_general_ci,
  `deleted_at` datetime DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_treatment_plan_id` (`treatment_plan_id`),
  KEY `idx_assigned_doctor_id` (`assigned_doctor_id`),
  KEY `idx_status` (`status`),
  CONSTRAINT `fk_tpp_doctor` FOREIGN KEY (`assigned_doctor_id`) REFERENCES `employees` (`id`),
  CONSTRAINT `fk_tpp_plan` FOREIGN KEY (`treatment_plan_id`) REFERENCES `treatment_plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `treatment_plans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `treatment_plans` (
  `id` int NOT NULL AUTO_INCREMENT,
  `plan_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪▒┘é┘à ╪د┘╪«╪╖╪ر',
  `patient_id` int NOT NULL,
  `plan_name_en` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `plan_name_ar` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `plan_description_en` text COLLATE utf8mb4_general_ci,
  `plan_description_ar` text COLLATE utf8mb4_general_ci,
  `expected_duration_days` int DEFAULT NULL COMMENT '╪د┘┘à╪»╪ر ╪د┘┘à╪ز┘ê┘é╪╣╪ر ╪ذ╪د┘╪د┘è╪د┘à',
  `total_estimated_cost` decimal(12,4) DEFAULT '0.0000',
  `status` enum('DRAFT','ACTIVE','IN_PROGRESS','COMPLETED','CANCELLED','ON_HOLD') COLLATE utf8mb4_general_ci DEFAULT 'DRAFT',
  `created_date` date NOT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `created_by` int DEFAULT NULL,
  `approved_by` int DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `notes` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `department_id` int DEFAULT NULL,
  `doctor_id` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `plan_number` (`plan_number`),
  KEY `fk_treatment_plans_patient` (`patient_id`),
  KEY `fk_treatment_plans_created_by` (`created_by`),
  KEY `fk_treatment_plans_approved_by` (`approved_by`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `treatment_referrals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `treatment_referrals` (
  `id` int NOT NULL AUTO_INCREMENT,
  `treatment_plan_id` int NOT NULL,
  `treatment_phase_id` int DEFAULT NULL COMMENT '╪د┘┘à╪▒╪ص┘╪ر ╪د┘┘à╪ز╪╣┘┘é╪ر ╪ذ╪د┘╪ح╪ص╪د┘╪ر',
  `patient_id` int NOT NULL,
  `referral_from_doctor_id` int NOT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ ╪د┘┘à╪ص┘è┘',
  `referral_from_department` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘é╪│┘à ╪د┘╪░┘è ╪ز┘à ╪د┘╪ح╪ص╪د┘╪ر ┘à┘┘ç',
  `referral_to_doctor_id` int NOT NULL COMMENT '╪د┘╪╖╪ذ┘è╪ذ ╪د┘┘à╪ص╪د┘ ╪ح┘┘è┘ç',
  `referral_to_department` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘┘é╪│┘à ╪د┘┘à╪ص╪د┘ ╪ح┘┘è┘ç',
  `referral_date` date NOT NULL,
  `reason` longtext COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪ح╪ص╪د┘╪ر',
  `priority` enum('ROUTINE','URGENT','STAT') COLLATE utf8mb4_general_ci DEFAULT 'ROUTINE',
  `status` enum('PENDING','ACCEPTED','REJECTED','COMPLETED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `referral_notes` longtext COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ╪د┘╪ح╪ص╪د┘╪ر',
  `followup_required` tinyint(1) DEFAULT '1' COMMENT '┘ç┘ ┘è╪ز╪╖┘╪ذ ┘à╪ز╪د╪ذ╪╣╪ر ┘╪د╪ص┘é╪ر╪ا',
  `followup_plan` longtext COLLATE utf8mb4_general_ci COMMENT '╪«╪╖╪ر ╪د┘┘à╪ز╪د╪ذ╪╣╪ر',
  `expected_appointment_date` date DEFAULT NULL COMMENT '╪د┘╪ز╪د╪▒┘è╪« ╪د┘┘à╪ز┘ê┘é╪╣ ┘┘┘à┘ê╪╣╪» ╪د┘╪ز╪د┘┘è',
  `deleted_at` datetime DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_patient_id` (`patient_id`),
  KEY `idx_treatment_plan_id` (`treatment_plan_id`),
  KEY `idx_from_doctor` (`referral_from_doctor_id`),
  KEY `idx_to_doctor` (`referral_to_doctor_id`),
  KEY `idx_status` (`status`),
  KEY `fk_tr_phase` (`treatment_phase_id`),
  CONSTRAINT `fk_tr_from_doc` FOREIGN KEY (`referral_from_doctor_id`) REFERENCES `employees` (`id`),
  CONSTRAINT `fk_tr_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tr_phase` FOREIGN KEY (`treatment_phase_id`) REFERENCES `treatment_plan_phases` (`id`),
  CONSTRAINT `fk_tr_plan` FOREIGN KEY (`treatment_plan_id`) REFERENCES `treatment_plans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tr_to_doc` FOREIGN KEY (`referral_to_doctor_id`) REFERENCES `employees` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_dashboard_widgets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_dashboard_widgets` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `widget_key` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `is_visible` tinyint(1) DEFAULT '1',
  `position` int DEFAULT '0',
  `sort_order` int DEFAULT '0',
  `settings` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_widget` (`user_id`,`widget_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_permissions` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `user_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à',
  `module_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘ê╪ص╪»╪ر',
  `allow_view` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪╣╪▒╪╢',
  `allow_add` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ح╪╢╪د┘╪ر',
  `allow_edit` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ز╪╣╪»┘è┘',
  `allow_delete` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ص╪░┘',
  `allow_export` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ز╪╡╪»┘è╪▒',
  `allow_print` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪╖╪ذ╪د╪╣╪ر',
  `statistics` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ح╪ص╪╡╪د╪خ┘è╪د╪ز',
  `manage` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ح╪»╪د╪▒╪ر',
  `cancel` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ح┘╪║╪د╪ة',
  `allow_approve` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘┘à┘ê╪د┘┘é╪ر',
  `allow_verify` tinyint(1) NOT NULL DEFAULT '0' COMMENT '╪│┘à╪د╪ص ╪د┘╪ز╪ص┘é┘é',
  `sort_order` int DEFAULT '0' COMMENT '╪ز╪▒╪ز┘è╪ذ ╪د┘╪╣╪▒╪╢',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ╪د┘┘╪┤╪د╪╖',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_user_module` (`user_id`,`module_id`),
  KEY `module_id` (`module_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6584 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪» ┘┘┘à╪│╪ز╪«╪»┘à',
  `username` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT '╪د╪│┘à ╪د┘┘à╪│╪ز╪«╪»┘à ┘╪ز╪│╪ش┘è┘ ╪د┘╪»╪«┘ê┘',
  `role_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪»┘ê╪▒ ╪د┘╪╡┘╪د╪ص┘è╪د╪ز┘è',
  `full_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪د╪│┘à ╪د┘┘â╪د┘à┘',
  `password` varchar(255) COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘â┘┘à╪ر ╪د┘┘à╪▒┘ê╪▒ (┘à╪┤┘╪▒╪ر)',
  `email` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪ذ╪▒┘è╪» ╪د┘╪ح┘┘â╪ز╪▒┘ê┘┘è',
  `phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘┘ç╪د╪ز┘',
  `two_factor_enabled` tinyint(1) DEFAULT '0' COMMENT '╪ز┘╪╣┘è┘ ╪د┘┘à╪╡╪د╪»┘é╪ر ╪د┘╪س┘╪د╪خ┘è╪ر',
  `two_factor_secret` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `two_factor_backup_codes` text COLLATE utf8mb4_general_ci,
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ╪╣╪د┘à╪ر',
  `employee_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à┘ê╪╕┘ ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '╪ص╪د┘╪ر ┘╪┤╪د╪╖ ╪د┘╪ص╪│╪د╪ذ',
  `last_login` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪»╪«┘ê┘',
  `login_attempts` int DEFAULT '0' COMMENT '╪╣╪»╪» ┘à╪ص╪د┘ê┘╪د╪ز ╪د┘╪»╪«┘ê┘ ╪د┘┘╪د╪┤┘╪ر',
  `locked_until` datetime DEFAULT NULL,
  `last_failed_login` datetime DEFAULT NULL,
  `remember_token` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘à╪▓ ╪ز╪░┘â╪▒ ╪د┘╪»╪«┘ê┘',
  `must_change_password` tinyint(1) DEFAULT '1' COMMENT '╪ح╪ش╪ذ╪د╪▒ ╪ز╪║┘è┘è╪▒ ┘â┘┘à╪ر ╪د┘┘à╪▒┘ê╪▒',
  `last_password_change` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪║┘è┘è╪▒ ┘┘â┘┘à╪ر ╪د┘┘à╪▒┘ê╪▒',
  `language` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'ar' COMMENT '┘╪║╪ر ╪د┘┘ê╪د╪ش┘ç╪ر ╪د┘┘à┘╪╢┘╪ر',
  `timezone` varchar(50) COLLATE utf8mb4_general_ci DEFAULT 'Asia/Damascus' COMMENT '╪د┘┘à┘╪╖┘é╪ر ╪د┘╪▓┘à┘┘è╪ر',
  `style_name` varchar(50) COLLATE utf8mb4_general_ci DEFAULT 'glass',
  `telegram_chat_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `theme_mode` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'dark',
  `effective_permissions` longtext COLLATE utf8mb4_general_ci COMMENT '╪د┘╪╡┘╪د╪ص┘è╪د╪ز ╪د┘┘╪╣╪د┘╪ر (JSON)',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `created_by` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `updated_by` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ص╪░┘ ╪د┘┘╪د╪╣┘à',
  `deleted_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪ص╪░┘ ╪د┘╪ص╪│╪د╪ذ',
  PRIMARY KEY (`id`),
  UNIQUE KEY `username_unique` (`username`),
  UNIQUE KEY `email_unique` (`email`),
  KEY `idx_role_id` (`role_id`),
  KEY `idx_employee` (`employee_id`)
) ENGINE=InnoDB AUTO_INCREMENT=63 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `visit_invoice_reminders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `visit_invoice_reminders` (
  `id` int NOT NULL AUTO_INCREMENT,
  `visit_id` int NOT NULL,
  `visit_number` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `patient_name` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `last_reminded_at` timestamp NULL DEFAULT NULL,
  `reminder_count` int DEFAULT '0',
  `is_resolved` tinyint(1) DEFAULT '0',
  `resolved_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_visit` (`visit_id`),
  KEY `idx_resolved` (`is_resolved`),
  KEY `idx_last_reminded` (`last_reminded_at`)
) ENGINE=InnoDB AUTO_INCREMENT=198 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `visit_procedures`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `visit_procedures` (
  `id` int NOT NULL AUTO_INCREMENT,
  `visit_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `service_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪«╪»┘à╪ر',
  `doctor_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪╖╪ذ┘è╪ذ',
  `assistant_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪د╪╣╪»',
  `procedure_date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح╪ش╪▒╪د╪ة',
  `tooth_number` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪▒┘é┘à ╪د┘╪│┘ (┘┘╪╖╪ذ┘è╪ر)',
  `teeth_range` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘╪╖╪د┘é ╪د┘╪ث╪│┘╪د┘',
  `patient_tooth_id` int NOT NULL,
  `quadrant` enum('UR','UL','LR','LL','ANTERIOR','POSTERIOR') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪▒╪ذ╪╣',
  `surface` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '╪د┘╪│╪╖╪ص',
  `quantity` int NOT NULL DEFAULT '1' COMMENT '╪د┘┘â┘à┘è╪ر',
  `unit_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪│╪╣╪▒ ╪د┘┘ê╪ص╪»╪ر',
  `total_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘╪│╪╣╪▒ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `discount_percentage` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪«╪╡┘à',
  `discount_amount` decimal(12,4) DEFAULT '0.0000' COMMENT '┘é┘è┘à╪ر ╪د┘╪«╪╡┘à',
  `final_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘╪│╪╣╪▒ ╪د┘┘┘ç╪د╪خ┘è',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ╪ح╪»╪د╪▒┘è╪ر',
  `clinical_notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز ╪│╪▒┘è╪▒┘è╪ر',
  `status` enum('PENDING','IN_PROGRESS','COMPLETED','CANCELLED','POSTPONED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING' COMMENT '╪ص╪د┘╪ر ╪د┘╪ح╪ش╪▒╪د╪ة',
  `requires_followup` tinyint(1) NOT NULL DEFAULT '0' COMMENT '┘ç┘ ┘è╪ص╪ز╪د╪ش ╪د┘╪ح╪ش╪▒╪د╪ة ╪ح┘┘ë ┘à╪ز╪د╪ذ╪╣╪ر',
  `suggested_followup_days` int DEFAULT NULL COMMENT '╪╣╪»╪» ╪د┘╪ث┘è╪د┘à ╪د┘┘à┘é╪ز╪▒╪ص╪ر ┘┘┘à╪ز╪د╪ذ╪╣╪ر',
  `suggested_followup_date` date DEFAULT NULL COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘à╪ز╪د╪ذ╪╣╪ر ╪د┘┘à┘é╪ز╪▒╪ص',
  `followup_appointment_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ┘à┘ê╪╣╪» ╪د┘┘à╪ز╪د╪ذ╪╣╪ر ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `followup_notification_sent` tinyint(1) NOT NULL DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪ح╪▒╪│╪د┘ ╪ح╪┤╪╣╪د╪▒ ╪د┘┘à╪ز╪د╪ذ╪╣╪ر',
  `cancellation_reason` text COLLATE utf8mb4_general_ci COMMENT '╪│╪ذ╪ذ ╪د┘╪ح┘╪║╪د╪ة',
  `is_billed` tinyint(1) DEFAULT '0' COMMENT '┘ç┘ ╪ز┘à ╪د┘┘┘ê╪ز╪▒╪ر',
  `invoice_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘╪د╪ز┘ê╪▒╪ر',
  `lab_request_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪╖┘╪ذ ╪د┘┘à╪«╪ز╪ذ╪▒',
  `prescription_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘ê╪╡┘╪ر',
  `imaging_id` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪ز╪╡┘ê┘è╪▒ ╪د┘┘à╪▒╪ز╪ذ╪╖',
  `start_time` time DEFAULT NULL COMMENT '┘ê┘é╪ز ╪د┘╪ذ╪»╪د┘è╪ر',
  `end_time` time DEFAULT NULL COMMENT '┘ê┘é╪ز ╪د┘┘┘ç╪د┘è╪ر',
  `duration_minutes` int DEFAULT NULL COMMENT '╪د┘┘à╪»╪ر ╪ذ╪د┘╪»┘é╪د╪خ┘é',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `visit_id` (`visit_id`),
  KEY `service_id` (`service_id`),
  KEY `doctor_id` (`doctor_id`),
  KEY `assistant_id` (`assistant_id`),
  KEY `invoice_id` (`invoice_id`),
  KEY `lab_request_id` (`lab_request_id`),
  KEY `idx_status` (`status`),
  KEY `fk_visit_procedures_imaging` (`imaging_id`),
  KEY `fk_visit_procedures_followup_appointment` (`followup_appointment_id`),
  KEY `idx_patient_tooth_id` (`patient_tooth_id`),
  KEY `idx_prescription_id` (`prescription_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `visit_services`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `visit_services` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `visit_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪▓┘è╪د╪▒╪ر',
  `service_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘╪«╪»┘à╪ر',
  `quantity` int NOT NULL DEFAULT '1' COMMENT '╪د┘┘â┘à┘è╪ر',
  `js_tooth` text COLLATE utf8mb4_general_ci COMMENT '╪ث╪▒┘é╪د┘à ╪د┘╪ث╪│┘╪د┘ ╪ذ╪╡┘è╪║╪ر ┘╪╡┘è╪ر (┘à┘╪╡┘ê┘╪ر ╪ذ┘ ;)',
  `unit_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪│╪╣╪▒ ╪د┘┘ê╪ص╪»╪ر',
  `total_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘╪│╪╣╪▒ ╪د┘╪ح╪ش┘à╪د┘┘è',
  `discount_percentage` decimal(5,2) DEFAULT '0.00' COMMENT '┘╪│╪ذ╪ر ╪د┘╪«╪╡┘à',
  `discount_amount` decimal(12,4) DEFAULT '0.0000' COMMENT '┘é┘è┘à╪ر ╪د┘╪«╪╡┘à',
  `final_price` decimal(12,4) NOT NULL DEFAULT '0.0000' COMMENT '╪د┘╪│╪╣╪▒ ╪د┘┘┘ç╪د╪خ┘è',
  `currency` varchar(10) COLLATE utf8mb4_general_ci DEFAULT 'USD' COMMENT '╪د┘╪╣┘à┘╪ر',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪ت╪«╪▒ ╪ز╪ص╪»┘è╪س',
  `created_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à┘╪┤╪خ',
  `updated_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘┘à╪ص╪»┘ّ╪س',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `deleted_by` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `visit_id` (`visit_id`),
  KEY `service_id` (`service_id`),
  KEY `idx_created_by` (`created_by`)
) ENGINE=InnoDB AUTO_INCREMENT=14204 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `vital_signs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `vital_signs` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '╪د┘┘à╪╣╪▒┘ ╪د┘┘╪▒┘è╪»',
  `source_type` enum('MEDICAL_RECORD','VISIT_PROCEDURE') COLLATE utf8mb4_general_ci NOT NULL COMMENT '┘┘ê╪╣ ╪د┘┘à╪╡╪»╪▒',
  `source_id` int NOT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪╡╪»╪▒',
  `recorded_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘┘é┘è╪د╪│',
  `blood_pressure_systolic` int DEFAULT NULL COMMENT '╪╢╪║╪╖ ╪د┘╪»┘à ╪د┘╪د┘┘é╪ذ╪د╪╢┘è',
  `blood_pressure_diastolic` int DEFAULT NULL COMMENT '╪╢╪║╪╖ ╪د┘╪»┘à ╪د┘╪د┘╪ذ╪│╪د╪╖┘è',
  `heart_rate` int DEFAULT NULL COMMENT '┘à╪╣╪»┘ ╪╢╪▒╪ذ╪د╪ز ╪د┘┘é┘╪ذ',
  `respiratory_rate` int DEFAULT NULL COMMENT '┘à╪╣╪»┘ ╪د┘╪ز┘┘╪│',
  `temperature` decimal(4,2) DEFAULT NULL COMMENT '╪»╪▒╪ش╪ر ╪د┘╪ص╪▒╪د╪▒╪ر',
  `oxygen_saturation` int DEFAULT NULL COMMENT '╪ز╪┤╪ذ╪╣ ╪د┘╪ث┘â╪│╪ش┘è┘',
  `blood_glucose` int DEFAULT NULL COMMENT '╪│┘â╪▒ ╪د┘╪»┘à',
  `weight` decimal(5,2) DEFAULT NULL COMMENT '╪د┘┘ê╪▓┘',
  `height` decimal(5,2) DEFAULT NULL COMMENT '╪د┘╪╖┘ê┘',
  `bmi` decimal(4,2) DEFAULT NULL COMMENT '┘à╪ج╪┤╪▒ ┘â╪ز┘╪ر ╪د┘╪ش╪│┘à',
  `pain_level` int DEFAULT NULL COMMENT '┘à╪│╪ز┘ê┘ë ╪د┘╪ث┘┘à',
  `consciousness_level` enum('ALERT','RESPONSIVE','UNRESPONSIVE','UNCONSCIOUS') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT '┘à╪│╪ز┘ê┘ë ╪د┘┘ê╪╣┘è',
  `notes` text COLLATE utf8mb4_general_ci COMMENT '┘à┘╪د╪ص╪╕╪د╪ز',
  `recorded_by` int DEFAULT NULL COMMENT '┘à╪╣╪▒┘ ╪د┘┘à╪│╪ز╪«╪»┘à ╪د┘╪░┘è ╪│╪ش┘',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '╪ز╪د╪▒┘è╪« ╪د┘╪ح┘╪┤╪د╪ة',
  PRIMARY KEY (`id`),
  KEY `idx_source` (`source_type`,`source_id`),
  KEY `recorded_by` (`recorded_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `whatsapp_campaign_recipients`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `whatsapp_campaign_recipients` (
  `id` int NOT NULL AUTO_INCREMENT,
  `patient_id` int DEFAULT NULL,
  `name` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `source_phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `wa_status` varchar(20) COLLATE utf8mb4_general_ci DEFAULT 'NEW',
  `wa_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `campaign_status` varchar(20) COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `error` text COLLATE utf8mb4_general_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_phone` (`phone`),
  KEY `idx_status` (`campaign_status`),
  KEY `idx_wa_status` (`wa_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `whatsapp_forwards`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `whatsapp_forwards` (
  `id` int NOT NULL AUTO_INCREMENT,
  `source_number` varchar(20) COLLATE utf8mb4_general_ci NOT NULL,
  `sender_jid` varchar(60) COLLATE utf8mb4_general_ci NOT NULL,
  `sender_phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `push_name` varchar(120) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `patient_id` int DEFAULT NULL,
  `patient_name` varchar(120) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `message_type` enum('text','image','audio','document','video','sticker','other') COLLATE utf8mb4_general_ci DEFAULT 'text',
  `body` text COLLATE utf8mb4_general_ci,
  `media_mime` varchar(80) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `media_filename` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `forwarded_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status` enum('forwarded','failed') COLLATE utf8mb4_general_ci DEFAULT 'forwarded',
  `error_message` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_source` (`source_number`),
  KEY `idx_sender` (`sender_phone`),
  KEY `idx_forwarded` (`forwarded_at`)
) ENGINE=InnoDB AUTO_INCREMENT=128 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `whatsapp_lid_mapping`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `whatsapp_lid_mapping` (
  `lid` varchar(40) COLLATE utf8mb4_general_ci NOT NULL,
  `phone` varchar(20) COLLATE utf8mb4_general_ci NOT NULL,
  `patient_name` varchar(120) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`lid`),
  KEY `idx_phone` (`phone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `whatsapp_queue`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `whatsapp_queue` (
  `id` int NOT NULL AUTO_INCREMENT,
  `recipient_phone` varchar(20) COLLATE utf8mb4_general_ci NOT NULL,
  `message` text COLLATE utf8mb4_general_ci NOT NULL,
  `status` enum('PENDING','SENT','FAILED') COLLATE utf8mb4_general_ci DEFAULT 'PENDING',
  `error_message` text COLLATE utf8mb4_general_ci,
  `appointment_id` int DEFAULT NULL,
  `notification_type` varchar(50) COLLATE utf8mb4_general_ci DEFAULT 'APPOINTMENT_REMINDER',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `sent_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=1029 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;



-- ============================================================
-- سلامة مالية: منع احتساب السند مرتين في التقارير
-- عند إنشاء حركة دفع مرتبطة بسند قبض، يُحدَّث السند برقم الحركة
-- فيُستبعد من مجموع المقبوضات في getFinancialSummary.
-- ============================================================

DROP TRIGGER IF EXISTS trg_payments_link_receivable;
CREATE TRIGGER trg_payments_link_receivable
AFTER INSERT ON payments
FOR EACH ROW
UPDATE receivables SET payment_id = NEW.id WHERE id = NEW.receivable_id;

DROP TRIGGER IF EXISTS trg_payments_relink_receivable;
CREATE TRIGGER trg_payments_relink_receivable
AFTER UPDATE ON payments
FOR EACH ROW
UPDATE receivables SET payment_id = NEW.id
WHERE id = NEW.receivable_id AND (payment_id IS NULL OR payment_id <> NEW.id);
