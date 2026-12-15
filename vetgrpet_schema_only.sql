-- MySQL dump 10.13  Distrib 8.4.13, for Win64 (x86_64)
--
-- Host: 127.0.0.1    Database: vetgrpet_db
-- ------------------------------------------------------
-- Server version	8.4.13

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

--
-- Table structure for table `account_role`
--

DROP TABLE IF EXISTS `account_role`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `account_role` (
  `account_role_id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_account_id` int unsigned NOT NULL,
  `role_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`account_role_id`),
  UNIQUE KEY `uk_account_role` (`user_account_id`,`role_id`,`business_unit_id`),
  KEY `role_id` (`role_id`),
  KEY `business_unit_id` (`business_unit_id`),
  CONSTRAINT `account_role_ibfk_1` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`),
  CONSTRAINT `account_role_ibfk_2` FOREIGN KEY (`role_id`) REFERENCES `role` (`role_id`),
  CONSTRAINT `account_role_ibfk_3` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1567 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `appointment`
--

DROP TABLE IF EXISTS `appointment`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `appointment` (
  `appointment_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `branch_id` int unsigned NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `appointment_status_id` int unsigned NOT NULL,
  `appointment_type` enum('medical','grooming') NOT NULL,
  `is_walk_in` tinyint(1) NOT NULL DEFAULT '0',
  `walk_in_arrived_at` datetime DEFAULT NULL,
  `walk_in_claimed_at` datetime DEFAULT NULL,
  `walk_in_claimed_by_employee_id` int unsigned DEFAULT NULL,
  `preferred_date` date NOT NULL,
  `preferred_time` time DEFAULT NULL,
  `appointment_begin` datetime DEFAULT NULL,
  `appointment_end` datetime DEFAULT NULL,
  `proposed_start_at` datetime DEFAULT NULL,
  `proposed_end_at` datetime DEFAULT NULL,
  `proposal_expires_at` datetime DEFAULT NULL COMMENT 'UTC timestamp when staff proposal soft-hold expires (20 min)',
  `counter_proposal_count` tinyint unsigned NOT NULL DEFAULT '0',
  `expiration_reason` varchar(255) DEFAULT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `checked_in_at` datetime DEFAULT NULL,
  `checked_in_by_user_id` int unsigned DEFAULT NULL,
  `checked_in_by_employee_id` int unsigned DEFAULT NULL,
  `started_at` datetime DEFAULT NULL,
  `started_by_employee_id` int unsigned DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `completed_by_employee_id` int unsigned DEFAULT NULL,
  `cancellation_reason` varchar(100) DEFAULT NULL,
  `cancelled_by_user_id` int unsigned DEFAULT NULL,
  `cancelled_by_employee_id` int unsigned DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  `no_show_at` datetime DEFAULT NULL,
  `no_show_by_employee_id` int unsigned DEFAULT NULL,
  `no_show_reason` varchar(255) DEFAULT NULL,
  `notes` text,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`appointment_id`),
  UNIQUE KEY `uq_appt_id_unit_customer` (`appointment_id`,`business_unit_id`,`customer_id`),
  UNIQUE KEY `uq_appt_id_unit` (`appointment_id`,`business_unit_id`),
  KEY `branch_id` (`branch_id`),
  KEY `customer_id` (`customer_id`),
  KEY `fk_appt_started_by_emp` (`started_by_employee_id`),
  KEY `fk_appt_completed_by_emp` (`completed_by_employee_id`),
  KEY `fk_appt_cancelled_by_user` (`cancelled_by_user_id`),
  KEY `fk_appt_cancelled_by_emp` (`cancelled_by_employee_id`),
  KEY `idx_appt_unit_status_date` (`business_unit_id`,`appointment_status_id`,`preferred_date`),
  KEY `idx_appt_unit_completed` (`business_unit_id`,`completed_at`),
  KEY `idx_appt_walkin_queue` (`business_unit_id`,`is_walk_in`,`walk_in_claimed_at`,`walk_in_arrived_at`),
  KEY `idx_appt_proposal_expires` (`appointment_status_id`,`proposal_expires_at`),
  KEY `fk_appt_checked_in_by_user` (`checked_in_by_user_id`),
  KEY `fk_appt_checked_in_by_emp` (`checked_in_by_employee_id`),
  KEY `fk_appt_no_show_by_emp` (`no_show_by_employee_id`),
  CONSTRAINT `appointment_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `appointment_ibfk_2` FOREIGN KEY (`branch_id`) REFERENCES `branch` (`branch_id`),
  CONSTRAINT `appointment_ibfk_3` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `appointment_ibfk_4` FOREIGN KEY (`appointment_status_id`) REFERENCES `appointment_status` (`appointment_status_id`),
  CONSTRAINT `fk_appt_cancelled_by_emp` FOREIGN KEY (`cancelled_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_appt_cancelled_by_user` FOREIGN KEY (`cancelled_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_appt_checked_in_by_emp` FOREIGN KEY (`checked_in_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_appt_checked_in_by_user` FOREIGN KEY (`checked_in_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_appt_completed_by_emp` FOREIGN KEY (`completed_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_appt_no_show_by_emp` FOREIGN KEY (`no_show_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_appt_started_by_emp` FOREIGN KEY (`started_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB AUTO_INCREMENT=172 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `appointment_grooming_participant`
--

DROP TABLE IF EXISTS `appointment_grooming_participant`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `appointment_grooming_participant` (
  `participant_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `appointment_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '3',
  `employee_id` int unsigned NOT NULL,
  `position_snapshot` varchar(100) NOT NULL,
  `first_participated_at` datetime NOT NULL,
  `last_participated_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`participant_id`),
  UNIQUE KEY `uq_agp_appt_employee` (`appointment_id`,`employee_id`),
  KEY `idx_agp_unit_appt` (`business_unit_id`,`appointment_id`),
  KEY `idx_agp_unit_employee_last` (`business_unit_id`,`employee_id`,`last_participated_at`),
  KEY `fk_agp_appt_unit` (`appointment_id`,`business_unit_id`),
  KEY `fk_agp_emp_unit` (`employee_id`,`business_unit_id`),
  CONSTRAINT `fk_agp_appt_unit` FOREIGN KEY (`appointment_id`, `business_unit_id`) REFERENCES `appointment` (`appointment_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_agp_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_agp_emp_unit` FOREIGN KEY (`employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_agp_grooming_unit` CHECK ((`business_unit_id` = 3)),
  CONSTRAINT `chk_agp_timestamps` CHECK ((`last_participated_at` >= `first_participated_at`))
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `appointment_pet`
--

DROP TABLE IF EXISTS `appointment_pet`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `appointment_pet` (
  `appointment_pet_id` int unsigned NOT NULL AUTO_INCREMENT,
  `appointment_id` int unsigned NOT NULL,
  `pet_id` int unsigned NOT NULL,
  PRIMARY KEY (`appointment_pet_id`),
  UNIQUE KEY `uk_appointment_pet` (`appointment_id`,`pet_id`),
  UNIQUE KEY `uq_appt_pet_id_appt_pet` (`appointment_pet_id`,`appointment_id`,`pet_id`),
  UNIQUE KEY `uq_appt_pet_id_appt` (`appointment_pet_id`,`appointment_id`),
  KEY `pet_id` (`pet_id`),
  CONSTRAINT `appointment_pet_ibfk_1` FOREIGN KEY (`appointment_id`) REFERENCES `appointment` (`appointment_id`),
  CONSTRAINT `appointment_pet_ibfk_2` FOREIGN KEY (`pet_id`) REFERENCES `pet` (`pet_id`)
) ENGINE=InnoDB AUTO_INCREMENT=168 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `appointment_status`
--

DROP TABLE IF EXISTS `appointment_status`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `appointment_status` (
  `appointment_status_id` int unsigned NOT NULL AUTO_INCREMENT,
  `status_name` varchar(50) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `sort_order` int NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`appointment_status_id`),
  UNIQUE KEY `status_name` (`status_name`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `audit_log`
--

DROP TABLE IF EXISTS `audit_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_log` (
  `log_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `actor_user_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned DEFAULT NULL,
  `action_code` varchar(100) NOT NULL,
  `target_type` varchar(60) DEFAULT NULL,
  `target_id` int unsigned DEFAULT NULL,
  `affected_employee_id` int unsigned DEFAULT NULL,
  `summary` varchar(500) NOT NULL,
  `old_value` varchar(255) DEFAULT NULL,
  `new_value` varchar(255) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`log_id`),
  KEY `actor_user_id` (`actor_user_id`),
  KEY `idx_audit_unit_created` (`business_unit_id`,`created_at`),
  KEY `idx_audit_affected` (`affected_employee_id`),
  CONSTRAINT `audit_log_ibfk_1` FOREIGN KEY (`actor_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL,
  CONSTRAINT `audit_log_ibfk_2` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=3532 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `branch`
--

DROP TABLE IF EXISTS `branch`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `branch` (
  `branch_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `branch_name` varchar(150) NOT NULL,
  `address_line1` varchar(255) DEFAULT NULL,
  `address_line2` varchar(255) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `province` varchar(100) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `branch_status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`branch_id`),
  UNIQUE KEY `uk_branch_name_unit` (`business_unit_id`,`branch_name`),
  CONSTRAINT `branch_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=83 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_position`
--

DROP TABLE IF EXISTS `business_position`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_position` (
  `position_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `position_name` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `position_status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`position_id`),
  UNIQUE KEY `uk_unit_position` (`business_unit_id`,`position_name`),
  CONSTRAINT `business_position_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=32 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_product`
--

DROP TABLE IF EXISTS `business_product`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_product` (
  `business_product_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `product_id` int unsigned NOT NULL,
  `selling_price` decimal(10,2) NOT NULL,
  `product_status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `requires_batch_tracking` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`business_product_id`),
  UNIQUE KEY `uk_business_product` (`business_unit_id`,`product_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `business_product_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `business_product_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `product` (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=535 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_settings`
--

DROP TABLE IF EXISTS `business_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_settings` (
  `setting_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `business_name` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_email` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `vet_lab_receiving_email` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vet_lost_to_followup_days` smallint unsigned NOT NULL DEFAULT '14',
  `contact_number` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `max_appointment_overlap_minutes` int unsigned NOT NULL DEFAULT '15',
  `min_appointment_start_gap_minutes` int unsigned NOT NULL DEFAULT '15',
  `cod_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `delivery_fee` decimal(10,2) DEFAULT NULL,
  `origin_barangay_id` int unsigned DEFAULT NULL,
  `road_detour_factor` decimal(4,2) NOT NULL DEFAULT '1.25',
  `same_barangay_delivery_fee` decimal(10,2) NOT NULL DEFAULT '25.00',
  `delivery_base_fee` decimal(10,2) NOT NULL DEFAULT '10.00',
  `delivery_base_distance_km` decimal(6,2) NOT NULL DEFAULT '0.13',
  `delivery_rate_tier1_per_km` decimal(10,2) NOT NULL DEFAULT '30.00',
  `delivery_rate_tier2_per_km` decimal(10,2) NOT NULL DEFAULT '9.00',
  `delivery_rate_tier3_per_km` decimal(10,2) NOT NULL DEFAULT '14.00',
  `gcash_mobile` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gcash_verified` tinyint(1) NOT NULL DEFAULT '0',
  `gcash_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `maya_mobile` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `maya_verified` tinyint(1) NOT NULL DEFAULT '0',
  `maya_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `timezone` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Asia/Manila',
  PRIMARY KEY (`setting_id`),
  UNIQUE KEY `business_unit_id` (`business_unit_id`),
  KEY `fk_bs_origin_barangay` (`origin_barangay_id`),
  CONSTRAINT `business_settings_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `fk_bs_origin_barangay` FOREIGN KEY (`origin_barangay_id`) REFERENCES `zamboanga_barangay` (`barangay_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `chk_biz_settings_delivery_fee_nonneg` CHECK (((`delivery_fee` is null) or (`delivery_fee` >= 0))),
  CONSTRAINT `chk_biz_settings_gcash_enabled_bool` CHECK ((`gcash_enabled` in (0,1))),
  CONSTRAINT `chk_biz_settings_maya_enabled_bool` CHECK ((`maya_enabled` in (0,1))),
  CONSTRAINT `chk_bs_vet_ltfu_days` CHECK ((`vet_lost_to_followup_days` >= 1))
) ENGINE=InnoDB AUTO_INCREMENT=36 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_unit`
--

DROP TABLE IF EXISTS `business_unit`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_unit` (
  `business_unit_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_name` varchar(100) NOT NULL,
  `business_unit_status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`business_unit_id`),
  UNIQUE KEY `business_unit_name` (`business_unit_name`)
) ENGINE=InnoDB AUTO_INCREMENT=104 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_unit_delivery_barangay`
--

DROP TABLE IF EXISTS `business_unit_delivery_barangay`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_unit_delivery_barangay` (
  `business_unit_id` int unsigned NOT NULL,
  `barangay_id` int unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`business_unit_id`,`barangay_id`),
  KEY `idx_budb_barangay` (`barangay_id`),
  CONSTRAINT `fk_budb_barangay` FOREIGN KEY (`barangay_id`) REFERENCES `zamboanga_barangay` (`barangay_id`) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT `fk_budb_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT `chk_budb_is_active_bool` CHECK ((`is_active` in (0,1)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cart`
--

DROP TABLE IF EXISTS `cart`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cart` (
  `cart_id` int unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`cart_id`),
  UNIQUE KEY `uk_customer_cart` (`customer_id`,`business_unit_id`),
  KEY `business_unit_id` (`business_unit_id`),
  CONSTRAINT `cart_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `cart_ibfk_2` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=524 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cart_item`
--

DROP TABLE IF EXISTS `cart_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cart_item` (
  `cart_item_id` int unsigned NOT NULL AUTO_INCREMENT,
  `cart_id` int unsigned NOT NULL,
  `business_product_id` int unsigned NOT NULL,
  `quantity` int NOT NULL DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`cart_item_id`),
  UNIQUE KEY `uk_cart_product` (`cart_id`,`business_product_id`),
  KEY `business_product_id` (`business_product_id`),
  CONSTRAINT `cart_item_ibfk_1` FOREIGN KEY (`cart_id`) REFERENCES `cart` (`cart_id`),
  CONSTRAINT `cart_item_ibfk_2` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=171 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `checkout_attempt`
--

DROP TABLE IF EXISTS `checkout_attempt`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `checkout_attempt` (
  `attempt_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `attempt_token` char(64) NOT NULL,
  `idempotency_key` varchar(128) NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `branch_id` int unsigned NOT NULL,
  `cart_id` int unsigned DEFAULT NULL,
  `payment_channel` enum('cod','online') NOT NULL,
  `fulfillment_method` enum('pickup','delivery') NOT NULL,
  `delivery_address_line1` varchar(255) DEFAULT NULL,
  `delivery_address_line2` varchar(255) DEFAULT NULL,
  `delivery_city` varchar(100) DEFAULT NULL,
  `delivery_province` varchar(100) DEFAULT NULL,
  `delivery_postal_code` varchar(20) DEFAULT NULL,
  `delivery_barangay_id` int unsigned DEFAULT NULL,
  `delivery_barangay_name` varchar(100) DEFAULT NULL,
  `estimated_delivery_km` decimal(6,2) DEFAULT NULL,
  `notes` text,
  `subtotal_amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `delivery_fee` decimal(12,2) NOT NULL DEFAULT '0.00',
  `expected_amount` decimal(12,2) NOT NULL,
  `attempt_status` enum('initiated','awaiting_payment','completed','expired','failed','reconciliation_required') NOT NULL DEFAULT 'initiated',
  `active_guard_key` varchar(64) GENERATED ALWAYS AS (if((`attempt_status` in (_utf8mb4'initiated',_utf8mb4'awaiting_payment')),concat(`customer_id`,_utf8mb4':',`business_unit_id`),NULL)) VIRTUAL,
  `order_id` int unsigned DEFAULT NULL,
  `provider_name` varchar(50) DEFAULT NULL,
  `provider_session_id` varchar(191) DEFAULT NULL,
  `provider_payment_id` varchar(191) DEFAULT NULL,
  `provider_checkout_url` varchar(500) DEFAULT NULL,
  `failure_reason` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  `completed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`attempt_id`),
  UNIQUE KEY `uk_checkout_attempt_token` (`attempt_token`),
  UNIQUE KEY `uk_checkout_attempt_idempotency` (`customer_id`,`business_unit_id`,`idempotency_key`),
  UNIQUE KEY `uk_checkout_attempt_order` (`order_id`),
  UNIQUE KEY `uk_checkout_attempt_provider_payment` (`provider_name`,`provider_payment_id`),
  UNIQUE KEY `uk_checkout_attempt_active_customer_bu` (`active_guard_key`),
  KEY `idx_checkout_attempt_customer_bu_status` (`customer_id`,`business_unit_id`,`attempt_status`),
  KEY `idx_checkout_attempt_provider_session` (`provider_name`,`provider_session_id`),
  KEY `fk_chk_att_bu` (`business_unit_id`),
  KEY `fk_chk_att_branch` (`branch_id`),
  KEY `fk_chk_att_cart` (`cart_id`),
  CONSTRAINT `fk_chk_att_branch` FOREIGN KEY (`branch_id`) REFERENCES `branch` (`branch_id`),
  CONSTRAINT `fk_chk_att_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `fk_chk_att_cart` FOREIGN KEY (`cart_id`) REFERENCES `cart` (`cart_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_chk_att_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `fk_chk_att_order` FOREIGN KEY (`order_id`) REFERENCES `customer_order` (`order_id`),
  CONSTRAINT `chk_chk_att_amount_nonneg` CHECK ((`expected_amount` >= 0)),
  CONSTRAINT `chk_chk_att_delivery_fee_nonneg` CHECK ((`delivery_fee` >= 0)),
  CONSTRAINT `chk_chk_att_subtotal_nonneg` CHECK ((`subtotal_amount` >= 0))
) ENGINE=InnoDB AUTO_INCREMENT=108 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `clinical_encounter`
--

DROP TABLE IF EXISTS `clinical_encounter`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `clinical_encounter` (
  `encounter_id` int unsigned NOT NULL AUTO_INCREMENT,
  `medical_record_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `pet_id` int unsigned NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `appointment_id` int unsigned DEFAULT NULL,
  `appointment_pet_id` int unsigned DEFAULT NULL,
  `encounter_type` enum('INITIAL','SAME_DAY_RETURN','REVISIT') NOT NULL DEFAULT 'INITIAL',
  `visit_number` int unsigned NOT NULL DEFAULT '1',
  `encounter_started_at` datetime NOT NULL,
  `visit_status` enum('IN_PROGRESS','AWAITING_TEST_RESULTS','FINALIZED','CLOSED_INCOMPLETE') NOT NULL DEFAULT 'IN_PROGRESS',
  `care_track` varchar(32) NOT NULL DEFAULT 'STANDARD_CONSULTATION',
  `attending_employee_id` int unsigned DEFAULT NULL,
  `assessment_stage` enum('PRELIMINARY','INTERIM','CONFIRMED') NOT NULL DEFAULT 'PRELIMINARY',
  `chief_complaint` varchar(500) DEFAULT NULL,
  `initial_assessment_completed_at` datetime DEFAULT NULL,
  `is_locked` tinyint(1) NOT NULL DEFAULT '0',
  `locked_at` datetime DEFAULT NULL,
  `locked_by_employee_id` int unsigned DEFAULT NULL,
  `presenting_complaint` text,
  `symptom_onset` varchar(255) DEFAULT NULL,
  `medical_history` text,
  `current_medications` text,
  `known_allergies` text,
  `additional_details` text,
  `weight_kg` decimal(6,2) DEFAULT NULL,
  `temperature_c` decimal(4,1) DEFAULT NULL,
  `heart_rate_bpm` smallint unsigned DEFAULT NULL,
  `respiratory_rate_rpm` smallint unsigned DEFAULT NULL,
  `hydration_status` varchar(80) DEFAULT NULL,
  `crt_seconds` varchar(40) DEFAULT NULL,
  `mucous_membranes` varchar(80) DEFAULT NULL,
  `body_condition_score` tinyint unsigned DEFAULT NULL,
  `weight_omitted_reason` varchar(255) DEFAULT NULL,
  `temperature_omitted_reason` varchar(255) DEFAULT NULL,
  `heart_rate_omitted_reason` varchar(255) DEFAULT NULL,
  `respiratory_rate_omitted_reason` varchar(255) DEFAULT NULL,
  `nursing_observations` text,
  `intake_status` enum('DRAFT','COMPLETED','SKIPPED') NOT NULL DEFAULT 'DRAFT',
  `intake_recorded_by_employee_id` int unsigned DEFAULT NULL,
  `intake_completed_at` datetime DEFAULT NULL,
  `vet_exam_findings` text,
  `examined_by_employee_id` int unsigned DEFAULT NULL,
  `examined_at` datetime DEFAULT NULL,
  `soap_assessment` text,
  `soap_plan` text,
  `declined_diagnostics_notes` text,
  `home_care_instructions` text,
  `warning_signs` text,
  `follow_up_instructions` text,
  `recommended_follow_up_date` date DEFAULT NULL,
  `revisit_required` tinyint(1) NOT NULL DEFAULT '0',
  `discharge_issued_by_employee_id` int unsigned DEFAULT NULL,
  `discharge_issued_at` datetime DEFAULT NULL,
  `finalized_at` datetime DEFAULT NULL,
  `finalized_by_employee_id` int unsigned DEFAULT NULL,
  `finalized_by_role` varchar(32) DEFAULT NULL,
  `finalized_by_user_id` int unsigned DEFAULT NULL,
  `finalization_type` enum('VETERINARIAN','NURSE_PROCEDURE') DEFAULT NULL,
  `has_post_finalization_addendum` tinyint(1) NOT NULL DEFAULT '0',
  `closed_incomplete_at` datetime DEFAULT NULL,
  `closed_incomplete_by_employee_id` int unsigned DEFAULT NULL,
  `closed_incomplete_by_user_id` int unsigned DEFAULT NULL,
  `closed_incomplete_reason` varchar(500) DEFAULT NULL,
  `created_by_user_id` int unsigned DEFAULT NULL,
  `updated_by_user_id` int unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`encounter_id`),
  UNIQUE KEY `uq_ce_id_record_unit` (`encounter_id`,`medical_record_id`,`business_unit_id`),
  KEY `idx_ce_record_started` (`medical_record_id`,`encounter_started_at`,`encounter_id`),
  KEY `idx_ce_pet_started` (`pet_id`,`encounter_started_at`),
  KEY `idx_ce_appt` (`appointment_id`,`appointment_pet_id`),
  KEY `fk_ce_business_unit` (`business_unit_id`),
  KEY `fk_ce_record_unit_pet_cust` (`medical_record_id`,`business_unit_id`,`pet_id`,`customer_id`),
  KEY `fk_ce_appt_unit_owner` (`appointment_id`,`business_unit_id`,`customer_id`),
  KEY `fk_ce_appt_pet_match` (`appointment_pet_id`,`appointment_id`,`pet_id`),
  KEY `fk_ce_locked_emp_unit` (`locked_by_employee_id`,`business_unit_id`),
  KEY `fk_ce_intake_emp_unit` (`intake_recorded_by_employee_id`,`business_unit_id`),
  KEY `fk_ce_examined_emp_unit` (`examined_by_employee_id`,`business_unit_id`),
  KEY `idx_ce_pet_status` (`pet_id`,`visit_status`,`encounter_started_at`),
  KEY `idx_ce_record_visit` (`medical_record_id`,`visit_number`),
  KEY `idx_ce_attending` (`attending_employee_id`),
  KEY `fk_ce_attending_emp_unit` (`attending_employee_id`,`business_unit_id`),
  KEY `fk_ce_finalized_emp_unit` (`finalized_by_employee_id`,`business_unit_id`),
  KEY `fk_ce_discharge_emp_unit` (`discharge_issued_by_employee_id`,`business_unit_id`),
  KEY `fk_ce_closed_emp_unit` (`closed_incomplete_by_employee_id`,`business_unit_id`),
  CONSTRAINT `fk_ce_appt_pet_match` FOREIGN KEY (`appointment_pet_id`, `appointment_id`, `pet_id`) REFERENCES `appointment_pet` (`appointment_pet_id`, `appointment_id`, `pet_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_appt_unit_owner` FOREIGN KEY (`appointment_id`, `business_unit_id`, `customer_id`) REFERENCES `appointment` (`appointment_id`, `business_unit_id`, `customer_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_attending_emp_unit` FOREIGN KEY (`attending_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_closed_emp_unit` FOREIGN KEY (`closed_incomplete_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_discharge_emp_unit` FOREIGN KEY (`discharge_issued_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_examined_emp_unit` FOREIGN KEY (`examined_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_finalized_emp_unit` FOREIGN KEY (`finalized_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_intake_emp_unit` FOREIGN KEY (`intake_recorded_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_locked_emp_unit` FOREIGN KEY (`locked_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ce_record_unit_pet_cust` FOREIGN KEY (`medical_record_id`, `business_unit_id`, `pet_id`, `customer_id`) REFERENCES `medical_record` (`medical_record_id`, `business_unit_id`, `pet_id`, `customer_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_ce_appt_pair` CHECK ((((`appointment_id` is null) and (`appointment_pet_id` is null)) or ((`appointment_id` is not null) and (`appointment_pet_id` is not null)))),
  CONSTRAINT `chk_ce_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB AUTO_INCREMENT=60 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Append-only physical visit/session tabs under a Veterinary Clinic medical_record; locking enforced at application layer.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `consultation_participants`
--

DROP TABLE IF EXISTS `consultation_participants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `consultation_participants` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `medical_record_id` int unsigned NOT NULL,
  `encounter_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `employee_id` int unsigned NOT NULL,
  `added_by_user_id` int unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cp_enc_emp` (`encounter_id`,`employee_id`),
  KEY `idx_cp_employee` (`employee_id`),
  KEY `fk_cp_record_unit` (`medical_record_id`,`business_unit_id`),
  KEY `fk_cp_added_by` (`added_by_user_id`),
  KEY `idx_cp_encounter_record_unit` (`encounter_id`,`medical_record_id`,`business_unit_id`),
  CONSTRAINT `fk_cp_added_by` FOREIGN KEY (`added_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_cp_employee` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_cp_encounter_record_unit` FOREIGN KEY (`encounter_id`, `medical_record_id`, `business_unit_id`) REFERENCES `clinical_encounter` (`encounter_id`, `medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_cp_record_unit` FOREIGN KEY (`medical_record_id`, `business_unit_id`) REFERENCES `medical_record` (`medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_cp_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Optional supporting clinical staff involved in a Unit-2 medical consultation (never overwrites attending_employee_id).';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `courier_cod_remittance`
--

DROP TABLE IF EXISTS `courier_cod_remittance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `courier_cod_remittance` (
  `remittance_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `remittance_reference` varchar(50) NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `courier_employee_id` int unsigned NOT NULL,
  `expected_total` decimal(12,2) NOT NULL,
  `remitted_total` decimal(12,2) NOT NULL,
  `verified_total` decimal(12,2) DEFAULT NULL,
  `remittance_status` enum('submitted','received','completed','verified','discrepancy','cancelled') NOT NULL DEFAULT 'submitted',
  `submitted_at` datetime NOT NULL,
  `verified_by_employee_id` int unsigned DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `notes` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`remittance_id`),
  UNIQUE KEY `uk_cod_remittance_ref` (`remittance_reference`),
  UNIQUE KEY `uk_cod_remit_id_bu` (`remittance_id`,`business_unit_id`),
  KEY `idx_cod_remit_bu_status` (`business_unit_id`,`remittance_status`),
  KEY `idx_cod_remit_courier` (`courier_employee_id`,`remittance_status`),
  KEY `fk_cod_remit_verifier` (`verified_by_employee_id`),
  CONSTRAINT `fk_cod_remit_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `fk_cod_remit_courier` FOREIGN KEY (`courier_employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `fk_cod_remit_verifier` FOREIGN KEY (`verified_by_employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `chk_cod_remit_expected_pos` CHECK ((`expected_total` > 0)),
  CONSTRAINT `chk_cod_remit_header_verified_tuple` CHECK ((((`remittance_status` in (_utf8mb4'submitted',_utf8mb4'received',_utf8mb4'completed')) and (`verified_total` is null) and (`verified_by_employee_id` is null) and (`verified_at` is null)) or ((`remittance_status` = _utf8mb4'verified') and (`verified_total` is not null) and (`verified_total` = `expected_total`) and (`verified_at` is not null)) or (`remittance_status` in (_utf8mb4'discrepancy',_utf8mb4'cancelled')))),
  CONSTRAINT `chk_cod_remit_no_self_verify` CHECK (((`verified_by_employee_id` is null) or (`verified_by_employee_id` <> `courier_employee_id`))),
  CONSTRAINT `chk_cod_remit_remitted_nonneg` CHECK ((`remitted_total` >= 0)),
  CONSTRAINT `chk_cod_remit_verified_nonneg` CHECK (((`verified_total` is null) or (`verified_total` >= 0)))
) ENGINE=InnoDB AUTO_INCREMENT=131 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `courier_cod_remittance_allocation`
--

DROP TABLE IF EXISTS `courier_cod_remittance_allocation`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `courier_cod_remittance_allocation` (
  `allocation_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `remittance_id` bigint unsigned NOT NULL,
  `payment_id` int unsigned NOT NULL,
  `order_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `expected_amount` decimal(12,2) NOT NULL,
  `allocated_amount` decimal(12,2) NOT NULL,
  `allocation_status` enum('active','released') NOT NULL DEFAULT 'active',
  `active_payment_id` int unsigned GENERATED ALWAYS AS (if((`allocation_status` = _utf8mb4'active'),`payment_id`,NULL)) VIRTUAL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`allocation_id`),
  UNIQUE KEY `uk_cod_alloc_remit_payment` (`remittance_id`,`payment_id`),
  UNIQUE KEY `uk_cod_alloc_id_remit_bu` (`allocation_id`,`remittance_id`,`business_unit_id`),
  UNIQUE KEY `uk_cod_alloc_active_payment` (`active_payment_id`),
  KEY `idx_cod_alloc_order` (`order_id`),
  KEY `idx_cod_alloc_bu_status` (`business_unit_id`,`allocation_status`),
  KEY `idx_cod_alloc_payment_order` (`payment_id`,`order_id`),
  KEY `idx_cod_alloc_order_bu` (`order_id`,`business_unit_id`),
  KEY `idx_cod_alloc_remit_bu` (`remittance_id`,`business_unit_id`),
  CONSTRAINT `fk_cod_alloc_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `fk_cod_alloc_order` FOREIGN KEY (`order_id`) REFERENCES `customer_order` (`order_id`),
  CONSTRAINT `fk_cod_alloc_order_bu` FOREIGN KEY (`order_id`, `business_unit_id`) REFERENCES `customer_order` (`order_id`, `business_unit_id`),
  CONSTRAINT `fk_cod_alloc_payment` FOREIGN KEY (`payment_id`) REFERENCES `payment` (`payment_id`),
  CONSTRAINT `fk_cod_alloc_payment_order` FOREIGN KEY (`payment_id`, `order_id`) REFERENCES `payment` (`payment_id`, `order_id`),
  CONSTRAINT `fk_cod_alloc_remittance` FOREIGN KEY (`remittance_id`) REFERENCES `courier_cod_remittance` (`remittance_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cod_alloc_remittance_bu` FOREIGN KEY (`remittance_id`, `business_unit_id`) REFERENCES `courier_cod_remittance` (`remittance_id`, `business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_cod_alloc_amount_bounds` CHECK (((`allocated_amount` >= 0) and (`allocated_amount` <= `expected_amount`))),
  CONSTRAINT `chk_cod_alloc_expected_pos` CHECK ((`expected_amount` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=198 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `courier_cod_remittance_legacy_auto_verify_setting`
--

DROP TABLE IF EXISTS `courier_cod_remittance_legacy_auto_verify_setting`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `courier_cod_remittance_legacy_auto_verify_setting` (
  `business_unit_id` int unsigned NOT NULL,
  `auto_verify_cod_remittance` tinyint(1) NOT NULL,
  `archived_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`business_unit_id`),
  CONSTRAINT `fk_cod_legacy_av_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_cod_legacy_av_bool` CHECK ((`auto_verify_cod_remittance` in (0,1)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `courier_cod_remittance_legacy_lifecycle`
--

DROP TABLE IF EXISTS `courier_cod_remittance_legacy_lifecycle`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `courier_cod_remittance_legacy_lifecycle` (
  `allocation_id` bigint unsigned NOT NULL,
  `remittance_id` bigint unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `legacy_batch_status` enum('submitted','completed','verified','discrepancy','cancelled') NOT NULL,
  `legacy_handover_status` enum('submitted','completed') NOT NULL,
  `legacy_completed_by_employee_id` int unsigned DEFAULT NULL,
  `legacy_completed_at` datetime DEFAULT NULL,
  `legacy_verification_status` enum('pending','verified') NOT NULL,
  `legacy_verified_by_employee_id` int unsigned DEFAULT NULL,
  `legacy_verified_at` datetime DEFAULT NULL,
  `legacy_verification_mode` enum('manual','auto_setting','manager_collection') DEFAULT NULL,
  `is_historically_closed` tinyint(1) NOT NULL DEFAULT '0',
  `archived_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`allocation_id`),
  KEY `idx_cod_legacy_remit` (`remittance_id`,`is_historically_closed`),
  KEY `idx_cod_legacy_bu` (`business_unit_id`),
  KEY `idx_cod_legacy_completed_emp` (`legacy_completed_by_employee_id`),
  KEY `idx_cod_legacy_verified_emp` (`legacy_verified_by_employee_id`),
  CONSTRAINT `fk_cod_legacy_alloc` FOREIGN KEY (`allocation_id`) REFERENCES `courier_cod_remittance_allocation` (`allocation_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cod_legacy_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cod_legacy_completed_emp` FOREIGN KEY (`legacy_completed_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cod_legacy_remit` FOREIGN KEY (`remittance_id`) REFERENCES `courier_cod_remittance` (`remittance_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cod_legacy_verified_emp` FOREIGN KEY (`legacy_verified_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_cod_legacy_closed_bool` CHECK ((`is_historically_closed` in (0,1)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `courier_cod_remittance_legacy_lifecycle_manifest`
--

DROP TABLE IF EXISTS `courier_cod_remittance_legacy_lifecycle_manifest`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `courier_cod_remittance_legacy_lifecycle_manifest` (
  `allocation_id` bigint unsigned NOT NULL,
  `remittance_id` bigint unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `expected_historically_closed` tinyint(1) NOT NULL DEFAULT '0',
  `recorded_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`allocation_id`),
  KEY `idx_cod_legacy_manifest_remit` (`remittance_id`),
  KEY `fk_cod_legacy_manifest_bu` (`business_unit_id`),
  CONSTRAINT `fk_cod_legacy_manifest_alloc` FOREIGN KEY (`allocation_id`) REFERENCES `courier_cod_remittance_allocation` (`allocation_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cod_legacy_manifest_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cod_legacy_manifest_remit` FOREIGN KEY (`remittance_id`) REFERENCES `courier_cod_remittance` (`remittance_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_cod_legacy_manifest_closed_bool` CHECK ((`expected_historically_closed` in (0,1)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `courier_cod_remittance_receipt_event`
--

DROP TABLE IF EXISTS `courier_cod_remittance_receipt_event`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `courier_cod_remittance_receipt_event` (
  `receipt_event_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `allocation_id` bigint unsigned NOT NULL,
  `remittance_id` bigint unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `acknowledgment_role` enum('receptionist','business_manager') NOT NULL,
  `acknowledged_by_employee_id` int unsigned NOT NULL,
  `acknowledged_by_user_account_id` int unsigned NOT NULL,
  `acknowledged_at` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`receipt_event_id`),
  UNIQUE KEY `uk_cod_receipt_alloc_role` (`allocation_id`,`acknowledgment_role`),
  KEY `idx_cod_receipt_remit_role` (`remittance_id`,`acknowledgment_role`),
  KEY `idx_cod_receipt_bu_time` (`business_unit_id`,`acknowledged_at`),
  KEY `idx_cod_receipt_emp` (`acknowledged_by_employee_id`),
  KEY `idx_cod_receipt_user` (`acknowledged_by_user_account_id`),
  KEY `fk_cod_receipt_alloc_remit_bu` (`allocation_id`,`remittance_id`,`business_unit_id`),
  CONSTRAINT `fk_cod_receipt_alloc_remit_bu` FOREIGN KEY (`allocation_id`, `remittance_id`, `business_unit_id`) REFERENCES `courier_cod_remittance_allocation` (`allocation_id`, `remittance_id`, `business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cod_receipt_emp` FOREIGN KEY (`acknowledged_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_cod_receipt_user` FOREIGN KEY (`acknowledged_by_user_account_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT
) ENGINE=InnoDB AUTO_INCREMENT=24 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customer`
--

DROP TABLE IF EXISTS `customer`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer` (
  `customer_id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_account_id` int unsigned NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `address_line1` varchar(255) DEFAULT NULL,
  `address_line2` varchar(255) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `province` varchar(100) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `address_barangay_id` int unsigned DEFAULT NULL,
  `address_barangay_name` varchar(100) DEFAULT NULL,
  `address_street` varchar(255) DEFAULT NULL,
  `address_unit` varchar(120) DEFAULT NULL,
  `gcash_mobile` varchar(30) DEFAULT NULL,
  `gcash_verified` tinyint(1) NOT NULL DEFAULT '0',
  `maya_mobile` varchar(30) DEFAULT NULL,
  `maya_verified` tinyint(1) NOT NULL DEFAULT '0',
  `customer_status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`customer_id`),
  UNIQUE KEY `user_account_id` (`user_account_id`),
  KEY `idx_customer_address_barangay` (`address_barangay_id`),
  CONSTRAINT `customer_ibfk_1` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`),
  CONSTRAINT `fk_customer_address_barangay` FOREIGN KEY (`address_barangay_id`) REFERENCES `zamboanga_barangay` (`barangay_id`) ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB AUTO_INCREMENT=288 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customer_notification`
--

DROP TABLE IF EXISTS `customer_notification`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_notification` (
  `notification_id` int unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int unsigned NOT NULL,
  `order_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned DEFAULT NULL,
  `type` varchar(50) NOT NULL,
  `title` varchar(150) NOT NULL,
  `message` text NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`notification_id`),
  KEY `idx_cn_customer_read_created` (`customer_id`,`is_read`,`created_at`),
  KEY `idx_cn_order` (`order_id`),
  KEY `fk_cn_unit` (`business_unit_id`),
  CONSTRAINT `fk_cn_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT `fk_cn_order` FOREIGN KEY (`order_id`) REFERENCES `customer_order` (`order_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_cn_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `chk_cn_is_read_bool` CHECK ((`is_read` in (0,1)))
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customer_order`
--

DROP TABLE IF EXISTS `customer_order`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_order` (
  `order_id` int unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `branch_id` int unsigned NOT NULL,
  `order_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `fulfillment_method` enum('pickup','delivery') NOT NULL DEFAULT 'pickup',
  `order_status` enum('pending','confirmed','processing','ready_for_pickup','out_for_delivery','completed','cancelled','delivery_failed','void') NOT NULL DEFAULT 'pending',
  `total_amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `subtotal_amount` decimal(12,2) DEFAULT NULL,
  `delivery_fee` decimal(12,2) NOT NULL DEFAULT '0.00',
  `delivery_address_line1` varchar(255) DEFAULT NULL,
  `delivery_address_line2` varchar(255) DEFAULT NULL,
  `delivery_city` varchar(100) DEFAULT NULL,
  `delivery_province` varchar(100) DEFAULT NULL,
  `delivery_postal_code` varchar(20) DEFAULT NULL,
  `delivery_barangay_id` int unsigned DEFAULT NULL,
  `delivery_barangay_name` varchar(100) DEFAULT NULL,
  `estimated_delivery_km` decimal(6,2) DEFAULT NULL,
  `notes` text,
  `delivery_failure_reason` varchar(255) DEFAULT NULL,
  `delivery_employee_id` int unsigned DEFAULT NULL,
  `delivery_failed_at` datetime DEFAULT NULL,
  `order_completed_at` datetime DEFAULT NULL,
  `cod_remittance_stage` enum('AWAITING_RECEPTIONIST','AWAITING_BM','RECEIVED_BY_BM') DEFAULT NULL,
  `cod_collected_at` datetime DEFAULT NULL,
  `receptionist_confirmed_by_employee_id` int unsigned DEFAULT NULL,
  `receptionist_confirmed_at` datetime DEFAULT NULL,
  `bm_confirmed_by_employee_id` int unsigned DEFAULT NULL,
  `bm_confirmed_at` datetime DEFAULT NULL,
  `rescheduled_date` date DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  `voided_by_user_id` int unsigned DEFAULT NULL,
  `voided_by_employee_id` int unsigned DEFAULT NULL,
  `void_removed_at` datetime DEFAULT NULL,
  `void_removed_by_user_id` int unsigned DEFAULT NULL,
  `void_removed_by_employee_id` int unsigned DEFAULT NULL,
  `failure_classification` enum('customer_caused','business_caused','courier_caused','disputed') DEFAULT NULL,
  `refund_eligibility` enum('ineligible','eligible','manual_review') DEFAULT NULL,
  `failure_classified_by_employee_id` int unsigned DEFAULT NULL,
  `failure_classified_at` datetime DEFAULT NULL,
  `dispute_notes` varchar(500) DEFAULT NULL,
  `dispute_resolved_by_employee_id` int unsigned DEFAULT NULL,
  `dispute_resolved_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`order_id`),
  UNIQUE KEY `uk_order_id_bu` (`order_id`,`business_unit_id`),
  KEY `customer_id` (`customer_id`),
  KEY `branch_id` (`branch_id`),
  KEY `fk_order_failure_classified_emp` (`failure_classified_by_employee_id`),
  KEY `fk_order_dispute_resolved_emp` (`dispute_resolved_by_employee_id`),
  KEY `idx_order_failure_classification` (`business_unit_id`,`failure_classification`,`refund_eligibility`),
  KEY `idx_order_bu_completed_at` (`business_unit_id`,`order_status`,`order_completed_at`),
  KEY `idx_order_bu_status_void_removed` (`business_unit_id`,`order_status`,`void_removed_at`),
  KEY `fk_order_voided_by_user` (`voided_by_user_id`),
  KEY `fk_order_voided_by_emp` (`voided_by_employee_id`),
  KEY `fk_order_void_removed_by_user` (`void_removed_by_user_id`),
  KEY `fk_order_void_removed_by_emp` (`void_removed_by_employee_id`),
  KEY `idx_co_delivery_barangay` (`delivery_barangay_id`),
  KEY `idx_co_unit_remit_stage` (`business_unit_id`,`cod_remittance_stage`,`cod_collected_at`),
  KEY `idx_co_dp_remit_stage` (`delivery_employee_id`,`cod_remittance_stage`,`cod_collected_at`),
  KEY `fk_co_recep_confirmed_emp` (`receptionist_confirmed_by_employee_id`),
  KEY `fk_co_bm_confirmed_emp` (`bm_confirmed_by_employee_id`),
  CONSTRAINT `customer_order_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `customer_order_ibfk_2` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `customer_order_ibfk_3` FOREIGN KEY (`branch_id`) REFERENCES `branch` (`branch_id`),
  CONSTRAINT `fk_co_bm_confirmed_emp` FOREIGN KEY (`bm_confirmed_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_co_delivery_barangay` FOREIGN KEY (`delivery_barangay_id`) REFERENCES `zamboanga_barangay` (`barangay_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_co_recep_confirmed_emp` FOREIGN KEY (`receptionist_confirmed_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_deliv_emp` FOREIGN KEY (`delivery_employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `fk_order_dispute_resolved_emp` FOREIGN KEY (`dispute_resolved_by_employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `fk_order_failure_classified_emp` FOREIGN KEY (`failure_classified_by_employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `fk_order_void_removed_by_emp` FOREIGN KEY (`void_removed_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_order_void_removed_by_user` FOREIGN KEY (`void_removed_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_order_voided_by_emp` FOREIGN KEY (`voided_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_order_voided_by_user` FOREIGN KEY (`voided_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_order_customer_failure_ineligible` CHECK (((`failure_classification` is null) or (`refund_eligibility` is null) or (`failure_classification` <> _utf8mb4'customer_caused') or (`refund_eligibility` = _utf8mb4'ineligible'))),
  CONSTRAINT `chk_order_customer_failure_strict` CHECK (((`failure_classification` is null) or (`failure_classification` <> _utf8mb4'customer_caused') or ((`refund_eligibility` is not null) and (`refund_eligibility` = _utf8mb4'ineligible')))),
  CONSTRAINT `chk_order_delivery_fee_nonneg` CHECK ((`delivery_fee` >= 0)),
  CONSTRAINT `chk_order_disputed_manual_review` CHECK (((`failure_classification` is null) or (`refund_eligibility` is null) or (`failure_classification` <> _utf8mb4'disputed') or (`refund_eligibility` = _utf8mb4'manual_review'))),
  CONSTRAINT `chk_order_disputed_strict` CHECK (((`failure_classification` is null) or (`failure_classification` <> _utf8mb4'disputed') or ((`refund_eligibility` is not null) and (`refund_eligibility` = _utf8mb4'manual_review')))),
  CONSTRAINT `chk_order_failure_eligibility_pair` CHECK ((((`failure_classification` is null) and (`refund_eligibility` is null)) or ((`failure_classification` is not null) and (`refund_eligibility` is not null)))),
  CONSTRAINT `chk_order_subtotal_nonneg` CHECK (((`subtotal_amount` is null) or (`subtotal_amount` >= 0))),
  CONSTRAINT `chk_order_void_removed_actor_pair` CHECK ((((`void_removed_at` is null) and (`void_removed_by_user_id` is null) and (`void_removed_by_employee_id` is null)) or ((`void_removed_at` is not null) and (`void_removed_by_user_id` is not null)))),
  CONSTRAINT `chk_order_void_removed_requires_void` CHECK (((`void_removed_at` is null) or (`order_status` = _utf8mb4'void'))),
  CONSTRAINT `chk_order_voided_requires_void` CHECK (((`voided_at` is null) or (`order_status` = _utf8mb4'void')))
) ENGINE=InnoDB AUTO_INCREMENT=916 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customer_registration_pending`
--

DROP TABLE IF EXISTS `customer_registration_pending`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_registration_pending` (
  `pending_id` int unsigned NOT NULL AUTO_INCREMENT,
  `session_token_hash` char(64) NOT NULL,
  `email` varchar(255) NOT NULL,
  `username` varchar(100) DEFAULT NULL,
  `first_name` varchar(100) NOT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `address_line1` varchar(255) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `province` varchar(100) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `otp_hash` char(64) DEFAULT NULL,
  `otp_expires_at` datetime DEFAULT NULL,
  `otp_attempts` tinyint unsigned NOT NULL DEFAULT '0',
  `cumulative_failed_attempts` tinyint unsigned NOT NULL DEFAULT '0',
  `last_sent_at` datetime DEFAULT NULL,
  `otp_verified_at` datetime DEFAULT NULL,
  `conflict_field` varchar(50) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`pending_id`),
  UNIQUE KEY `uk_pending_session_token` (`session_token_hash`),
  KEY `idx_pending_email` (`email`),
  KEY `idx_pending_expires` (`expires_at`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customer_review`
--

DROP TABLE IF EXISTS `customer_review`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_review` (
  `review_id` int unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned DEFAULT NULL,
  `rating` tinyint unsigned NOT NULL,
  `review_title` varchar(150) NOT NULL,
  `comment` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`review_id`),
  KEY `customer_id` (`customer_id`),
  KEY `business_unit_id` (`business_unit_id`),
  CONSTRAINT `customer_review_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `customer_review_ibfk_2` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `chk_review_rating` CHECK ((`rating` between 1 and 5))
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `delivery_attempt`
--

DROP TABLE IF EXISTS `delivery_attempt`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `delivery_attempt` (
  `attempt_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `attempt_number` tinyint unsigned NOT NULL,
  `courier_employee_id` int unsigned NOT NULL,
  `dispatched_by_user_id` int unsigned NOT NULL,
  `dispatched_at` datetime DEFAULT NULL,
  `outcome` enum('in_progress','completed','failed') NOT NULL DEFAULT 'in_progress',
  `active_order_id` int unsigned GENERATED ALWAYS AS (if((`outcome` = _utf8mb4'in_progress'),`order_id`,NULL)) VIRTUAL,
  `failure_reason` varchar(255) DEFAULT NULL,
  `failed_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `confirmed_items_match` tinyint(1) NOT NULL DEFAULT '0',
  `confirmed_quantities_match` tinyint(1) NOT NULL DEFAULT '0',
  `confirmed_no_damage` tinyint(1) NOT NULL DEFAULT '0',
  `confirmed_by_employee_id` int unsigned DEFAULT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`attempt_id`),
  UNIQUE KEY `uk_da_order_attempt_num` (`order_id`,`attempt_number`),
  UNIQUE KEY `uk_da_active_order` (`active_order_id`),
  KEY `idx_da_order_outcome` (`order_id`,`outcome`),
  KEY `idx_da_bu_order` (`business_unit_id`,`order_id`,`attempt_number`),
  KEY `idx_da_courier_dispatched` (`courier_employee_id`,`dispatched_at`),
  KEY `fk_da_order_bu` (`order_id`,`business_unit_id`),
  KEY `fk_da_dispatched_user` (`dispatched_by_user_id`),
  KEY `fk_da_confirmed_emp` (`confirmed_by_employee_id`),
  CONSTRAINT `fk_da_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_da_confirmed_emp` FOREIGN KEY (`confirmed_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_da_courier_emp` FOREIGN KEY (`courier_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_da_dispatched_user` FOREIGN KEY (`dispatched_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_da_order_bu` FOREIGN KEY (`order_id`, `business_unit_id`) REFERENCES `customer_order` (`order_id`, `business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_da_attempt_number_range` CHECK ((`attempt_number` between 1 and 4)),
  CONSTRAINT `chk_da_confirm_booleans` CHECK (((`confirmed_items_match` in (0,1)) and (`confirmed_quantities_match` in (0,1)) and (`confirmed_no_damage` in (0,1)))),
  CONSTRAINT `chk_da_outcome_timestamps` CHECK ((((`outcome` = _utf8mb4'in_progress') and (`failed_at` is null) and (`completed_at` is null) and (`failure_reason` is null)) or ((`outcome` = _utf8mb4'completed') and (`completed_at` is not null) and (`failed_at` is null) and (`failure_reason` is null)) or ((`outcome` = _utf8mb4'failed') and (`failed_at` is not null) and (`completed_at` is null) and (`failure_reason` is not null) and (char_length(trim(`failure_reason`)) > 0)))),
  CONSTRAINT `chk_da_retry_confirmations` CHECK (((`attempt_number` = 1) or ((`confirmed_items_match` = 1) and (`confirmed_quantities_match` = 1) and (`confirmed_no_damage` = 1) and (`confirmed_by_employee_id` is not null) and (`confirmed_by_employee_id` = `courier_employee_id`) and (`confirmed_at` is not null)))),
  CONSTRAINT `chk_da_retry_dispatched_at` CHECK (((`attempt_number` = 1) or (`dispatched_at` is not null)))
) ENGINE=InnoDB AUTO_INCREMENT=21 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `diagnostic_report_file`
--

DROP TABLE IF EXISTS `diagnostic_report_file`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `diagnostic_report_file` (
  `report_file_id` int unsigned NOT NULL AUTO_INCREMENT,
  `medical_record_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `pet_id` int unsigned NOT NULL,
  `report_series_key` varchar(64) NOT NULL,
  `version_number` int unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `superseded_by_file_id` int unsigned DEFAULT NULL,
  `superseded_reason` varchar(500) DEFAULT NULL,
  `file_path` varchar(500) NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `mime_type` varchar(120) NOT NULL,
  `file_size_bytes` bigint unsigned NOT NULL,
  `external_facility_name` varchar(200) DEFAULT NULL,
  `result_reported_date` date DEFAULT NULL,
  `uploaded_by_employee_id` int unsigned DEFAULT NULL,
  `uploaded_by_user_id` int unsigned NOT NULL,
  `uploaded_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`report_file_id`),
  UNIQUE KEY `uq_drf_record_series_ver` (`medical_record_id`,`report_series_key`,`version_number`),
  UNIQUE KEY `uq_drf_id_record_unit` (`report_file_id`,`medical_record_id`,`business_unit_id`),
  UNIQUE KEY `uq_drf_id_record_unit_series` (`report_file_id`,`medical_record_id`,`business_unit_id`,`report_series_key`),
  KEY `idx_drf_record_active` (`medical_record_id`,`is_active`,`uploaded_at`),
  KEY `idx_drf_superseded_by` (`superseded_by_file_id`,`medical_record_id`,`business_unit_id`,`report_series_key`),
  KEY `fk_drf_business_unit` (`business_unit_id`),
  KEY `fk_drf_record_unit_pet` (`medical_record_id`,`business_unit_id`,`pet_id`),
  KEY `fk_drf_uploaded_emp_unit` (`uploaded_by_employee_id`,`business_unit_id`),
  KEY `fk_drf_uploaded_user` (`uploaded_by_user_id`),
  CONSTRAINT `fk_drf_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_drf_record_unit_pet` FOREIGN KEY (`medical_record_id`, `business_unit_id`, `pet_id`) REFERENCES `medical_record` (`medical_record_id`, `business_unit_id`, `pet_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_drf_superseded_by` FOREIGN KEY (`superseded_by_file_id`, `medical_record_id`, `business_unit_id`, `report_series_key`) REFERENCES `diagnostic_report_file` (`report_file_id`, `medical_record_id`, `business_unit_id`, `report_series_key`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_drf_uploaded_emp_unit` FOREIGN KEY (`uploaded_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_drf_uploaded_user` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_drf_version_pos` CHECK ((`version_number` >= 1)),
  CONSTRAINT `chk_drf_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Versioned diagnostic report files; superseding preserves prior files and associations; single active version per series enforced transactionally by application.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `diagnostic_test_report_file`
--

DROP TABLE IF EXISTS `diagnostic_test_report_file`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `diagnostic_test_report_file` (
  `diagnostic_test_id` int unsigned NOT NULL,
  `report_file_id` int unsigned NOT NULL,
  `medical_record_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `linked_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`diagnostic_test_id`,`report_file_id`),
  KEY `idx_dtrf_report_record_unit` (`report_file_id`,`medical_record_id`,`business_unit_id`),
  KEY `idx_dtrf_record_unit` (`medical_record_id`,`business_unit_id`),
  KEY `fk_dtrf_test_record_unit` (`diagnostic_test_id`,`medical_record_id`,`business_unit_id`),
  CONSTRAINT `fk_dtrf_report_record_unit` FOREIGN KEY (`report_file_id`, `medical_record_id`, `business_unit_id`) REFERENCES `diagnostic_report_file` (`report_file_id`, `medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_dtrf_test_record_unit` FOREIGN KEY (`diagnostic_test_id`, `medical_record_id`, `business_unit_id`) REFERENCES `medical_diagnostic_test` (`diagnostic_test_id`, `medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_dtrf_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Links diagnostic tests to versioned report files within the exact same medical_record_id and business_unit_id = 2.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `email_otp_failure_log`
--

DROP TABLE IF EXISTS `email_otp_failure_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `email_otp_failure_log` (
  `failure_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `failed_at` datetime NOT NULL,
  PRIMARY KEY (`failure_id`),
  KEY `idx_failure_email_failed` (`email`,`failed_at`),
  KEY `idx_failure_failed_at` (`failed_at`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `email_otp_send_log`
--

DROP TABLE IF EXISTS `email_otp_send_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `email_otp_send_log` (
  `log_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `sent_at` datetime NOT NULL,
  PRIMARY KEY (`log_id`),
  KEY `idx_send_email_sent` (`email`,`sent_at`),
  KEY `idx_send_ip_sent` (`ip_address`,`sent_at`),
  KEY `idx_send_sent_at` (`sent_at`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employee`
--

DROP TABLE IF EXISTS `employee`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee` (
  `employee_id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_account_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned DEFAULT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `position` varchar(100) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `employee_status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`employee_id`),
  UNIQUE KEY `user_account_id` (`user_account_id`),
  UNIQUE KEY `uq_employee_id_unit` (`employee_id`,`business_unit_id`),
  KEY `fk_employee_business_unit` (`business_unit_id`),
  CONSTRAINT `employee_ibfk_1` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`),
  CONSTRAINT `fk_employee_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1131 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employee_attendance`
--

DROP TABLE IF EXISTS `employee_attendance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_attendance` (
  `attendance_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `employee_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `attendance_date` date NOT NULL,
  `attendance_status` enum('free','occupied_on_duty') NOT NULL DEFAULT 'free',
  `source` enum('manager_approved','manager_self_confirm') NOT NULL DEFAULT 'manager_approved',
  `request_id` bigint unsigned DEFAULT NULL,
  `submitted_interface` varchar(64) DEFAULT NULL,
  `attributed_role` varchar(100) DEFAULT NULL,
  `checked_in_at` datetime NOT NULL,
  `check_out_time` datetime DEFAULT NULL,
  `check_out_type` enum('MANUAL_EARLY','AUTO') DEFAULT NULL,
  `checked_out_by` int unsigned DEFAULT NULL,
  `check_out_reason` varchar(255) DEFAULT NULL,
  `approved_by_user_id` int unsigned NOT NULL,
  `approved_by_employee_id` int unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`attendance_id`),
  UNIQUE KEY `uk_ea_emp_bu_date` (`employee_id`,`business_unit_id`,`attendance_date`),
  UNIQUE KEY `uk_ea_request` (`request_id`),
  KEY `idx_ea_bu_date_status` (`business_unit_id`,`attendance_date`,`attendance_status`),
  KEY `fk_ea_req_scope` (`request_id`,`business_unit_id`,`employee_id`,`attendance_date`),
  KEY `fk_ea_app_user` (`approved_by_user_id`),
  KEY `fk_ea_app_emp` (`approved_by_employee_id`),
  KEY `idx_ea_open_shifts` (`check_out_time`,`attendance_date`,`business_unit_id`),
  KEY `fk_ea_checked_out_by` (`checked_out_by`),
  CONSTRAINT `fk_ea_app_emp` FOREIGN KEY (`approved_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ea_app_user` FOREIGN KEY (`approved_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ea_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ea_checked_out_by` FOREIGN KEY (`checked_out_by`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ea_employee` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ea_req_scope` FOREIGN KEY (`request_id`, `business_unit_id`, `employee_id`, `attendance_date`) REFERENCES `employee_attendance_request` (`request_id`, `business_unit_id`, `employee_id`, `attendance_date`) ON DELETE RESTRICT,
  CONSTRAINT `chk_ea_source_request` CHECK ((((`source` = _utf8mb4'manager_approved') and (`request_id` is not null)) or ((`source` = _utf8mb4'manager_self_confirm') and (`request_id` is null) and (`approved_by_employee_id` is not null) and (`approved_by_employee_id` = `employee_id`))))
) ENGINE=InnoDB AUTO_INCREMENT=153 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employee_attendance_request`
--

DROP TABLE IF EXISTS `employee_attendance_request`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_attendance_request` (
  `request_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `employee_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `attendance_date` date NOT NULL,
  `request_status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `requested_by_user_id` int unsigned NOT NULL,
  `requested_at` datetime NOT NULL,
  `request_note` varchar(255) DEFAULT NULL,
  `submitted_interface` varchar(64) DEFAULT NULL,
  `attributed_role` varchar(100) DEFAULT NULL,
  `decided_by_user_id` int unsigned DEFAULT NULL,
  `decided_by_employee_id` int unsigned DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decision_note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`request_id`),
  UNIQUE KEY `uk_ear_id_bu_emp_date` (`request_id`,`business_unit_id`,`employee_id`,`attendance_date`),
  UNIQUE KEY `uk_ear_emp_bu_date` (`employee_id`,`business_unit_id`,`attendance_date`),
  KEY `idx_ear_bu_date_status` (`business_unit_id`,`attendance_date`,`request_status`),
  KEY `idx_ear_emp_date` (`employee_id`,`attendance_date`),
  KEY `fk_ear_req_user` (`requested_by_user_id`),
  KEY `fk_ear_dec_user` (`decided_by_user_id`),
  KEY `fk_ear_dec_emp` (`decided_by_employee_id`),
  CONSTRAINT `fk_ear_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ear_dec_emp` FOREIGN KEY (`decided_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ear_dec_user` FOREIGN KEY (`decided_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ear_employee` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ear_req_user` FOREIGN KEY (`requested_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_ear_decision_consistency` CHECK ((((`request_status` = _utf8mb4'pending') and (`decided_by_user_id` is null) and (`decided_by_employee_id` is null) and (`decided_at` is null)) or ((`request_status` in (_utf8mb4'approved',_utf8mb4'rejected')) and (`decided_by_user_id` is not null) and (`decided_at` is not null))))
) ENGINE=InnoDB AUTO_INCREMENT=24 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employee_invitation`
--

DROP TABLE IF EXISTS `employee_invitation`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_invitation` (
  `invitation_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_account_id` int unsigned DEFAULT NULL,
  `employee_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `invited_email` varchar(255) NOT NULL,
  `active_pending_email` varchar(255) GENERATED ALWAYS AS ((case when (`status` = _utf8mb4'pending') then `invited_email` else NULL end)) STORED,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `username` varchar(100) DEFAULT NULL,
  `active_pending_username` varchar(100) GENERATED ALWAYS AS ((case when ((`status` = _utf8mb4'pending') and (`username` is not null)) then `username` else NULL end)) STORED,
  `phone` varchar(30) DEFAULT NULL,
  `position_id` int unsigned DEFAULT NULL,
  `position_name` varchar(100) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `status` enum('pending','accepted','revoked','expired') NOT NULL DEFAULT 'pending',
  `expires_at` datetime NOT NULL,
  `accepted_at` datetime DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `revoke_reason` varchar(100) DEFAULT NULL,
  `replaced_invitation_id` bigint unsigned DEFAULT NULL,
  `email_submission_status` enum('pending','submitted','failed') NOT NULL DEFAULT 'pending',
  `email_submitted_at` datetime DEFAULT NULL,
  `email_failed_at` datetime DEFAULT NULL,
  `email_error` varchar(255) DEFAULT NULL,
  `created_by_user_id` int unsigned DEFAULT NULL,
  `is_legacy_quarantined` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`invitation_id`),
  UNIQUE KEY `uk_emp_inv_token_hash` (`token_hash`),
  UNIQUE KEY `uk_emp_inv_active_pending_email` (`active_pending_email`),
  UNIQUE KEY `uk_emp_inv_active_pending_username` (`active_pending_username`),
  KEY `idx_emp_inv_employee_status` (`employee_id`,`status`),
  KEY `idx_emp_inv_user_status` (`user_account_id`,`status`),
  KEY `idx_emp_inv_unit_status_created` (`business_unit_id`,`status`,`created_at`),
  KEY `idx_emp_inv_status_expires` (`status`,`expires_at`),
  KEY `fk_emp_inv_creator` (`created_by_user_id`),
  KEY `fk_emp_inv_position` (`position_id`),
  KEY `fk_emp_inv_replaced` (`replaced_invitation_id`),
  KEY `idx_emp_inv_email_status` (`invited_email`,`status`,`invitation_id`),
  KEY `idx_emp_inv_unit_status_expires` (`business_unit_id`,`status`,`expires_at`,`created_at`),
  CONSTRAINT `fk_emp_inv_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `fk_emp_inv_creator` FOREIGN KEY (`created_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_emp_inv_employee` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `fk_emp_inv_position` FOREIGN KEY (`position_id`) REFERENCES `business_position` (`position_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_emp_inv_replaced` FOREIGN KEY (`replaced_invitation_id`) REFERENCES `employee_invitation` (`invitation_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_emp_inv_user` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`),
  CONSTRAINT `chk_emp_inv_email_ts` CHECK ((((`email_submission_status` <> _utf8mb4'submitted') or (`email_submitted_at` is not null)) and ((`email_submission_status` <> _utf8mb4'failed') or (`email_failed_at` is not null)))),
  CONSTRAINT `chk_emp_inv_expiry_window` CHECK ((`expires_at` > `created_at`)),
  CONSTRAINT `chk_emp_inv_identity_pair` CHECK ((((`user_account_id` is null) and (`employee_id` is null)) or ((`user_account_id` is not null) and (`employee_id` is not null)))),
  CONSTRAINT `chk_emp_inv_mutually_exclusive` CHECK (((`accepted_at` is null) or (`revoked_at` is null))),
  CONSTRAINT `chk_emp_inv_status_links` CHECK ((((`status` = _utf8mb4'accepted') and (`user_account_id` is not null) and (`employee_id` is not null) and (`accepted_at` is not null)) or ((`status` <> _utf8mb4'accepted') and (`accepted_at` is null) and (((`user_account_id` is null) and (`employee_id` is null)) or (`is_legacy_quarantined` = 1))))),
  CONSTRAINT `chk_emp_inv_terminal_ts` CHECK ((((`status` <> _utf8mb4'accepted') or (`accepted_at` is not null)) and ((`status` <> _utf8mb4'revoked') or (`revoked_at` is not null)))),
  CONSTRAINT `chk_emp_inv_token_hash_len` CHECK ((char_length(`token_hash`) = 64))
) ENGINE=InnoDB AUTO_INCREMENT=83 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employee_invitation_role`
--

DROP TABLE IF EXISTS `employee_invitation_role`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_invitation_role` (
  `invitation_id` bigint unsigned NOT NULL,
  `role_id` int unsigned NOT NULL,
  PRIMARY KEY (`invitation_id`,`role_id`),
  KEY `fk_emp_inv_role_role` (`role_id`),
  CONSTRAINT `fk_emp_inv_role_invitation` FOREIGN KEY (`invitation_id`) REFERENCES `employee_invitation` (`invitation_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_emp_inv_role_role` FOREIGN KEY (`role_id`) REFERENCES `role` (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employee_work_status`
--

DROP TABLE IF EXISTS `employee_work_status`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_work_status` (
  `status_id` int unsigned NOT NULL AUTO_INCREMENT,
  `employee_id` int unsigned NOT NULL,
  `work_status` enum('On Duty','Free','Not Present') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Free',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`status_id`),
  UNIQUE KEY `employee_id` (`employee_id`),
  CONSTRAINT `employee_work_status_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `inventory`
--

DROP TABLE IF EXISTS `inventory`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory` (
  `inventory_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_product_id` int unsigned NOT NULL,
  `on_hand` int NOT NULL DEFAULT '0',
  `committed` int NOT NULL DEFAULT '0',
  `in_transit` int NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`inventory_id`),
  UNIQUE KEY `business_product_id` (`business_product_id`),
  CONSTRAINT `inventory_ibfk_1` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`),
  CONSTRAINT `chk_inventory_committed_ge_in_transit` CHECK ((`committed` >= `in_transit`)),
  CONSTRAINT `chk_inventory_committed_nonneg` CHECK ((`committed` >= 0)),
  CONSTRAINT `chk_inventory_in_transit_nonneg` CHECK ((`in_transit` >= 0)),
  CONSTRAINT `chk_inventory_on_hand_nonneg` CHECK ((`on_hand` >= 0))
) ENGINE=InnoDB AUTO_INCREMENT=523 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `inventory_access_key`
--

DROP TABLE IF EXISTS `inventory_access_key`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_access_key` (
  `key_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `key_code` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_by_employee_id` int unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` datetime NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `revoked_by_employee_id` int unsigned DEFAULT NULL,
  PRIMARY KEY (`key_id`),
  UNIQUE KEY `key_code` (`key_code`),
  KEY `idx_inv_key_unit_active_exp` (`business_unit_id`,`is_active`,`expires_at`),
  KEY `fk_inv_key_emp` (`created_by_employee_id`),
  KEY `fk_inv_key_revoked_by` (`revoked_by_employee_id`),
  CONSTRAINT `fk_inv_key_emp` FOREIGN KEY (`created_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_inv_key_revoked_by` FOREIGN KEY (`revoked_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_inv_key_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `inventory_batch`
--

DROP TABLE IF EXISTS `inventory_batch`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_batch` (
  `batch_id` int unsigned NOT NULL AUTO_INCREMENT,
  `inventory_id` int unsigned NOT NULL,
  `batch_number` varchar(100) NOT NULL,
  `expiration_date` date DEFAULT NULL,
  `quantity` int NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`batch_id`),
  KEY `inventory_id` (`inventory_id`),
  CONSTRAINT `inventory_batch_ibfk_1` FOREIGN KEY (`inventory_id`) REFERENCES `inventory` (`inventory_id`)
) ENGINE=InnoDB AUTO_INCREMENT=258 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `inventory_hold`
--

DROP TABLE IF EXISTS `inventory_hold`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_hold` (
  `hold_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `attempt_id` bigint unsigned NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `hold_status` enum('active','converted','released','expired') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL,
  `expires_at` datetime NOT NULL,
  `converted_at` datetime DEFAULT NULL,
  `released_at` datetime DEFAULT NULL,
  `release_reason` varchar(100) DEFAULT NULL,
  `converted_order_id` int unsigned DEFAULT NULL,
  PRIMARY KEY (`hold_id`),
  UNIQUE KEY `uk_inv_hold_attempt` (`attempt_id`),
  UNIQUE KEY `uk_inv_hold_converted_order` (`converted_order_id`),
  KEY `idx_inv_hold_status_expires` (`hold_status`,`expires_at`),
  KEY `idx_inv_hold_customer_bu_status` (`customer_id`,`business_unit_id`,`hold_status`),
  KEY `fk_inv_hold_bu` (`business_unit_id`),
  CONSTRAINT `fk_inv_hold_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `checkout_attempt` (`attempt_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_inv_hold_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `fk_inv_hold_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `fk_inv_hold_order` FOREIGN KEY (`converted_order_id`) REFERENCES `customer_order` (`order_id`),
  CONSTRAINT `chk_inv_hold_window` CHECK ((`expires_at` > `created_at`))
) ENGINE=InnoDB AUTO_INCREMENT=61 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `inventory_hold_item`
--

DROP TABLE IF EXISTS `inventory_hold_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_hold_item` (
  `hold_item_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `hold_id` bigint unsigned NOT NULL,
  `inventory_id` int unsigned DEFAULT NULL,
  `business_product_id` int unsigned NOT NULL,
  `quantity` int NOT NULL,
  `unit_price` decimal(10,2) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`hold_item_id`),
  KEY `idx_hold_item_inv` (`inventory_id`,`hold_id`),
  KEY `idx_hold_item_hold` (`hold_id`),
  KEY `fk_hold_item_bp` (`business_product_id`),
  CONSTRAINT `fk_hold_item_bp` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`),
  CONSTRAINT `fk_hold_item_hold` FOREIGN KEY (`hold_id`) REFERENCES `inventory_hold` (`hold_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_hold_item_inv` FOREIGN KEY (`inventory_id`) REFERENCES `inventory` (`inventory_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_hold_item_price_nonneg` CHECK ((`unit_price` >= 0)),
  CONSTRAINT `chk_hold_item_qty_positive` CHECK ((`quantity` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=64 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `inventory_movement`
--

DROP TABLE IF EXISTS `inventory_movement`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_movement` (
  `movement_id` int unsigned NOT NULL AUTO_INCREMENT,
  `inventory_id` int unsigned NOT NULL,
  `batch_id` int unsigned DEFAULT NULL,
  `sale_item_id` int unsigned DEFAULT NULL,
  `reservation_id` int unsigned DEFAULT NULL,
  `movement_type` varchar(50) NOT NULL,
  `quantity` int NOT NULL,
  `movement_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `notes` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`movement_id`),
  KEY `inventory_id` (`inventory_id`),
  KEY `batch_id` (`batch_id`),
  KEY `sale_item_id` (`sale_item_id`),
  KEY `reservation_id` (`reservation_id`),
  CONSTRAINT `inventory_movement_ibfk_1` FOREIGN KEY (`inventory_id`) REFERENCES `inventory` (`inventory_id`),
  CONSTRAINT `inventory_movement_ibfk_2` FOREIGN KEY (`batch_id`) REFERENCES `inventory_batch` (`batch_id`),
  CONSTRAINT `inventory_movement_ibfk_3` FOREIGN KEY (`sale_item_id`) REFERENCES `sale_item` (`sale_item_id`),
  CONSTRAINT `inventory_movement_ibfk_4` FOREIGN KEY (`reservation_id`) REFERENCES `inventory_reservation` (`reservation_id`)
) ENGINE=InnoDB AUTO_INCREMENT=866 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `inventory_reservation`
--

DROP TABLE IF EXISTS `inventory_reservation`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_reservation` (
  `reservation_id` int unsigned NOT NULL AUTO_INCREMENT,
  `order_item_id` int unsigned NOT NULL,
  `inventory_id` int unsigned NOT NULL,
  `batch_id` int unsigned DEFAULT NULL,
  `reserved_quantity` int NOT NULL,
  `reservation_status` enum('active','in_transit','returned_pending_inspection','fulfilled','cancelled') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`reservation_id`),
  KEY `batch_id` (`batch_id`),
  KEY `order_item_id` (`order_item_id`),
  KEY `inventory_id` (`inventory_id`),
  KEY `idx_inv_res_inv_status` (`inventory_id`,`reservation_status`),
  KEY `idx_inv_res_item_status` (`order_item_id`,`reservation_status`),
  CONSTRAINT `inventory_reservation_ibfk_1` FOREIGN KEY (`order_item_id`) REFERENCES `order_item` (`order_item_id`),
  CONSTRAINT `inventory_reservation_ibfk_2` FOREIGN KEY (`inventory_id`) REFERENCES `inventory` (`inventory_id`),
  CONSTRAINT `inventory_reservation_ibfk_3` FOREIGN KEY (`batch_id`) REFERENCES `inventory_batch` (`batch_id`),
  CONSTRAINT `chk_inv_res_qty_positive` CHECK ((`reserved_quantity` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=694 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `invoice_item`
--

DROP TABLE IF EXISTS `invoice_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_item` (
  `invoice_item_id` int unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int unsigned NOT NULL,
  `item_type` enum('SERVICE','MEDICATION') NOT NULL DEFAULT 'SERVICE',
  `performed_service_id` int unsigned DEFAULT NULL,
  `service_id` int unsigned DEFAULT NULL,
  `description` varchar(255) NOT NULL DEFAULT '',
  `unit_price` decimal(10,2) NOT NULL,
  `quantity` int NOT NULL DEFAULT '1',
  `line_total` decimal(10,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`invoice_item_id`),
  KEY `performed_service_id` (`performed_service_id`),
  KEY `idx_ii_service_id` (`service_id`),
  KEY `idx_ii_invoice_type` (`invoice_id`,`item_type`),
  CONSTRAINT `fk_ii_service_id` FOREIGN KEY (`service_id`) REFERENCES `service` (`service_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `invoice_item_ibfk_1` FOREIGN KEY (`invoice_id`) REFERENCES `service_invoice` (`invoice_id`),
  CONSTRAINT `invoice_item_ibfk_2` FOREIGN KEY (`performed_service_id`) REFERENCES `performed_service` (`performed_service_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `legacy_admin_role_migration_audit`
--

DROP TABLE IF EXISTS `legacy_admin_role_migration_audit`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `legacy_admin_role_migration_audit` (
  `archive_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_account_id` int unsigned NOT NULL,
  `email` varchar(255) NOT NULL,
  `was_global_system_admin` tinyint(1) NOT NULL DEFAULT '0',
  `legacy_role_name` varchar(60) NOT NULL,
  `legacy_business_unit_id` int unsigned NOT NULL,
  `had_other_unit_roles` tinyint(1) NOT NULL DEFAULT '0',
  `migration_action` varchar(64) NOT NULL,
  `archived_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`archive_id`),
  UNIQUE KEY `uk_legacy_admin_role_archive` (`user_account_id`,`legacy_role_name`,`legacy_business_unit_id`),
  KEY `idx_legacy_admin_role_action` (`migration_action`),
  CONSTRAINT `fk_legacy_admin_audit_user` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `legacy_inventory_manager_role_migration_audit`
--

DROP TABLE IF EXISTS `legacy_inventory_manager_role_migration_audit`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `legacy_inventory_manager_role_migration_audit` (
  `archive_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_account_id` int unsigned NOT NULL,
  `email` varchar(255) NOT NULL,
  `legacy_business_unit_id` int unsigned NOT NULL,
  `had_other_unit_roles` tinyint(1) NOT NULL DEFAULT '0',
  `migration_action` varchar(64) NOT NULL,
  `archived_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`archive_id`),
  UNIQUE KEY `uk_legacy_im_role_archive` (`user_account_id`,`legacy_business_unit_id`),
  KEY `idx_legacy_im_role_action` (`migration_action`),
  CONSTRAINT `fk_legacy_im_audit_user` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `medical_diagnostic_test`
--

DROP TABLE IF EXISTS `medical_diagnostic_test`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medical_diagnostic_test` (
  `diagnostic_test_id` int unsigned NOT NULL AUTO_INCREMENT,
  `medical_record_id` int unsigned NOT NULL,
  `encounter_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `pet_id` int unsigned NOT NULL,
  `test_name` varchar(200) NOT NULL,
  `test_category` enum('BLOOD_WORK','URINALYSIS','IMAGING','CYTOLOGY','PARASITOLOGY','MICROBIOLOGY','CARDIOLOGY','OTHER') NOT NULL DEFAULT 'BLOOD_WORK',
  `referral_reference_code` varchar(40) DEFAULT NULL,
  `testing_location` enum('IN_HOUSE','EXTERNAL_REFERRAL') NOT NULL DEFAULT 'IN_HOUSE',
  `suggested_facility_name` varchar(200) DEFAULT NULL,
  `suggested_facility_address` varchar(300) DEFAULT NULL,
  `prep_instructions` text,
  `status` enum('PENDING','IN_PROGRESS','RESULTS_SUBMITTED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'PENDING',
  `ordered_by_employee_id` int unsigned DEFAULT NULL,
  `ordered_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `result_summary` text,
  `reference_range` varchar(255) DEFAULT NULL,
  `clinical_interpretation` text,
  `is_abnormal` tinyint(1) NOT NULL DEFAULT '0',
  `result_recorded_by_employee_id` int unsigned DEFAULT NULL,
  `result_recorded_at` datetime DEFAULT NULL,
  `reviewed_by_employee_id` int unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`diagnostic_test_id`),
  UNIQUE KEY `uq_mdt_id_record_unit` (`diagnostic_test_id`,`medical_record_id`,`business_unit_id`),
  KEY `idx_mdt_unit_status_ordered` (`business_unit_id`,`status`,`ordered_at`),
  KEY `idx_mdt_record` (`medical_record_id`),
  KEY `idx_mdt_pet` (`pet_id`),
  KEY `fk_mdt_ordered_emp_unit` (`ordered_by_employee_id`,`business_unit_id`),
  KEY `fk_mdt_recorded_emp_unit` (`result_recorded_by_employee_id`,`business_unit_id`),
  KEY `fk_mdt_reviewed_emp_unit` (`reviewed_by_employee_id`,`business_unit_id`),
  KEY `idx_mdt_encounter_record_unit` (`encounter_id`,`medical_record_id`,`business_unit_id`),
  KEY `fk_mdt_record_unit_pet` (`medical_record_id`,`business_unit_id`,`pet_id`),
  CONSTRAINT `fk_mdt_encounter_record_unit` FOREIGN KEY (`encounter_id`, `medical_record_id`, `business_unit_id`) REFERENCES `clinical_encounter` (`encounter_id`, `medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mdt_ordered_emp_unit` FOREIGN KEY (`ordered_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mdt_pet` FOREIGN KEY (`pet_id`) REFERENCES `pet` (`pet_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mdt_record_unit_pet` FOREIGN KEY (`medical_record_id`, `business_unit_id`, `pet_id`) REFERENCES `medical_record` (`medical_record_id`, `business_unit_id`, `pet_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mdt_recorded_emp_unit` FOREIGN KEY (`result_recorded_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mdt_reviewed_emp_unit` FOREIGN KEY (`reviewed_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mdt_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_mdt_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB AUTO_INCREMENT=60 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `medical_prescription`
--

DROP TABLE IF EXISTS `medical_prescription`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medical_prescription` (
  `prescription_id` int unsigned NOT NULL AUTO_INCREMENT,
  `prescription_number` varchar(32) NOT NULL,
  `medical_record_id` int unsigned NOT NULL,
  `encounter_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `pet_id` int unsigned NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `prescribed_by_employee_id` int unsigned DEFAULT NULL,
  `prescribed_by_user_id` int unsigned NOT NULL,
  `medication_name` varchar(200) NOT NULL,
  `strength` varchar(80) DEFAULT NULL,
  `dosage` varchar(120) NOT NULL,
  `route` varchar(60) NOT NULL DEFAULT 'Oral (PO)',
  `frequency` varchar(120) NOT NULL,
  `duration` varchar(120) NOT NULL,
  `quantity` varchar(80) DEFAULT NULL,
  `refills_allowed` tinyint unsigned NOT NULL DEFAULT '0',
  `is_clinic_pickup_only` tinyint(1) NOT NULL DEFAULT '0',
  `instructions` text NOT NULL,
  `rx_status` enum('ACTIVE','COMPLETED','DISCONTINUED') NOT NULL DEFAULT 'ACTIVE',
  `collection_status` enum('EXTERNAL_OR_UNFULFILLED','PENDING_CLINIC_PICKUP','COLLECTED') NOT NULL DEFAULT 'EXTERNAL_OR_UNFULFILLED',
  `collected_at` datetime DEFAULT NULL,
  `collected_by_employee_id` int unsigned DEFAULT NULL,
  `status_reason` varchar(255) DEFAULT NULL,
  `issued_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`prescription_id`),
  UNIQUE KEY `uq_medical_rx_number` (`prescription_number`),
  KEY `idx_mp_unit_status_issued` (`business_unit_id`,`rx_status`,`issued_at`),
  KEY `idx_mp_record` (`medical_record_id`),
  KEY `idx_mp_pet` (`pet_id`),
  KEY `fk_mp_customer` (`customer_id`),
  KEY `fk_mp_prescriber_user` (`prescribed_by_user_id`),
  KEY `fk_mp_prescriber_emp_unit` (`prescribed_by_employee_id`,`business_unit_id`),
  KEY `fk_mp_collected_emp_unit` (`collected_by_employee_id`,`business_unit_id`),
  KEY `fk_mp_record_unit_pet_cust` (`medical_record_id`,`business_unit_id`,`pet_id`,`customer_id`),
  KEY `idx_mp_encounter_record_unit` (`encounter_id`,`medical_record_id`,`business_unit_id`),
  CONSTRAINT `fk_mp_collected_emp_unit` FOREIGN KEY (`collected_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mp_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mp_encounter_record_unit` FOREIGN KEY (`encounter_id`, `medical_record_id`, `business_unit_id`) REFERENCES `clinical_encounter` (`encounter_id`, `medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mp_pet` FOREIGN KEY (`pet_id`) REFERENCES `pet` (`pet_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mp_prescriber_emp_unit` FOREIGN KEY (`prescribed_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mp_prescriber_user` FOREIGN KEY (`prescribed_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mp_record_unit_pet_cust` FOREIGN KEY (`medical_record_id`, `business_unit_id`, `pet_id`, `customer_id`) REFERENCES `medical_record` (`medical_record_id`, `business_unit_id`, `pet_id`, `customer_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mp_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_mp_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB AUTO_INCREMENT=51 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `medical_record`
--

DROP TABLE IF EXISTS `medical_record`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medical_record` (
  `medical_record_id` int unsigned NOT NULL AUTO_INCREMENT,
  `record_number` varchar(32) NOT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `appointment_id` int unsigned DEFAULT NULL,
  `appointment_pet_id` int unsigned DEFAULT NULL,
  `pet_id` int unsigned NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `attending_employee_id` int unsigned DEFAULT NULL,
  `consultation_date` date NOT NULL,
  `encounter_started_at` datetime NOT NULL,
  `initial_assessment_completed_at` datetime DEFAULT NULL,
  `record_status` enum('IN_PROGRESS','AWAITING_TEST_RESULTS','FINALIZED','REVISED','CLOSED_INCOMPLETE') NOT NULL DEFAULT 'IN_PROGRESS',
  `assessment_stage` enum('PRELIMINARY','INTERIM','CONFIRMED') NOT NULL DEFAULT 'PRELIMINARY',
  `weight_kg` decimal(6,2) DEFAULT NULL,
  `temperature_c` decimal(4,1) DEFAULT NULL,
  `heart_rate_bpm` smallint unsigned DEFAULT NULL,
  `respiratory_rate_rpm` smallint unsigned DEFAULT NULL,
  `hydration_status` varchar(80) DEFAULT NULL,
  `crt_seconds` varchar(40) DEFAULT NULL,
  `mucous_membranes` varchar(80) DEFAULT NULL,
  `body_condition_score` tinyint unsigned DEFAULT NULL,
  `physical_notes` text,
  `chief_complaint` varchar(255) DEFAULT NULL,
  `soap_subjective` text,
  `soap_objective` text,
  `soap_assessment` text,
  `soap_plan` text,
  `declined_diagnostics_notes` text,
  `revision_count` int unsigned NOT NULL DEFAULT '0',
  `has_post_finalization_addendum` tinyint(1) NOT NULL DEFAULT '0',
  `finalized_at` datetime DEFAULT NULL,
  `finalized_by_employee_id` int unsigned DEFAULT NULL,
  `finalized_by_user_id` int unsigned DEFAULT NULL,
  `finalization_type` enum('VETERINARIAN','NURSE_PROCEDURE') DEFAULT NULL,
  `last_revised_at` datetime DEFAULT NULL,
  `last_revised_by_employee_id` int unsigned DEFAULT NULL,
  `last_revised_by_user_id` int unsigned DEFAULT NULL,
  `closed_incomplete_at` datetime DEFAULT NULL,
  `closed_incomplete_by_employee_id` int unsigned DEFAULT NULL,
  `closed_incomplete_by_user_id` int unsigned DEFAULT NULL,
  `closed_incomplete_reason` varchar(500) DEFAULT NULL,
  `home_care_instructions` text,
  `warning_signs` text,
  `follow_up_instructions` text,
  `recommended_follow_up_date` date DEFAULT NULL,
  `revisit_required` tinyint(1) NOT NULL DEFAULT '0',
  `discharge_issued_by_employee_id` int unsigned DEFAULT NULL,
  `discharge_issued_at` datetime DEFAULT NULL,
  `created_by_user_id` int unsigned DEFAULT NULL,
  `updated_by_user_id` int unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`medical_record_id`),
  UNIQUE KEY `uq_medical_record_number` (`record_number`),
  UNIQUE KEY `uq_mr_id_unit` (`medical_record_id`,`business_unit_id`),
  UNIQUE KEY `uq_mr_id_unit_pet` (`medical_record_id`,`business_unit_id`,`pet_id`),
  UNIQUE KEY `uq_mr_id_unit_pet_cust` (`medical_record_id`,`business_unit_id`,`pet_id`,`customer_id`),
  UNIQUE KEY `uq_mr_pet_id` (`pet_id`),
  KEY `idx_mr_unit_status_date` (`business_unit_id`,`record_status`,`consultation_date`),
  KEY `idx_mr_pet_date` (`pet_id`,`consultation_date`),
  KEY `idx_mr_appt` (`appointment_id`),
  KEY `idx_mr_attending` (`attending_employee_id`),
  KEY `fk_mr_customer` (`customer_id`),
  KEY `fk_mr_finalized_user` (`finalized_by_user_id`),
  KEY `fk_mr_revised_user` (`last_revised_by_user_id`),
  KEY `fk_mr_created_user` (`created_by_user_id`),
  KEY `fk_mr_updated_user` (`updated_by_user_id`),
  KEY `fk_mr_pet_owner` (`pet_id`,`customer_id`),
  KEY `fk_mr_appt_unit_owner` (`appointment_id`,`business_unit_id`,`customer_id`),
  KEY `fk_mr_appt_pet_match` (`appointment_pet_id`,`appointment_id`,`pet_id`),
  KEY `fk_mr_attending_emp_unit` (`attending_employee_id`,`business_unit_id`),
  KEY `fk_mr_finalized_emp_unit` (`finalized_by_employee_id`,`business_unit_id`),
  KEY `fk_mr_revised_emp_unit` (`last_revised_by_employee_id`,`business_unit_id`),
  KEY `fk_mr_closed_emp_unit` (`closed_incomplete_by_employee_id`,`business_unit_id`),
  KEY `fk_mr_closed_user` (`closed_incomplete_by_user_id`),
  KEY `fk_mr_discharge_emp_unit` (`discharge_issued_by_employee_id`,`business_unit_id`),
  KEY `idx_mr_unit_status_started` (`business_unit_id`,`record_status`,`encounter_started_at`),
  CONSTRAINT `fk_mr_appt_pet_match` FOREIGN KEY (`appointment_pet_id`, `appointment_id`, `pet_id`) REFERENCES `appointment_pet` (`appointment_pet_id`, `appointment_id`, `pet_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mr_appt_unit_owner` FOREIGN KEY (`appointment_id`, `business_unit_id`, `customer_id`) REFERENCES `appointment` (`appointment_id`, `business_unit_id`, `customer_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mr_attending_emp_unit` FOREIGN KEY (`attending_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mr_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mr_closed_emp_unit` FOREIGN KEY (`closed_incomplete_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mr_closed_user` FOREIGN KEY (`closed_incomplete_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mr_created_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_mr_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mr_discharge_emp_unit` FOREIGN KEY (`discharge_issued_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mr_finalized_emp_unit` FOREIGN KEY (`finalized_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mr_finalized_user` FOREIGN KEY (`finalized_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_mr_pet` FOREIGN KEY (`pet_id`) REFERENCES `pet` (`pet_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mr_pet_owner` FOREIGN KEY (`pet_id`, `customer_id`) REFERENCES `pet` (`pet_id`, `customer_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mr_revised_emp_unit` FOREIGN KEY (`last_revised_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mr_revised_user` FOREIGN KEY (`last_revised_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_mr_updated_user` FOREIGN KEY (`updated_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_mr_appt_pair` CHECK ((((`appointment_id` is null) and (`appointment_pet_id` is null)) or ((`appointment_id` is not null) and (`appointment_pet_id` is not null)))),
  CONSTRAINT `chk_mr_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB AUTO_INCREMENT=126 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `medical_record_addenda`
--

DROP TABLE IF EXISTS `medical_record_addenda`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medical_record_addenda` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `medical_record_id` int unsigned NOT NULL,
  `encounter_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `employee_id` int unsigned DEFAULT NULL,
  `user_account_id` int unsigned DEFAULT NULL,
  `author_role` varchar(40) NOT NULL,
  `note_body` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_mra_record_created` (`medical_record_id`,`created_at`,`id`),
  KEY `idx_mra_employee` (`employee_id`),
  KEY `fk_mra_record_unit` (`medical_record_id`,`business_unit_id`),
  KEY `fk_mra_user` (`user_account_id`),
  KEY `idx_mra_encounter_record_unit` (`encounter_id`,`medical_record_id`,`business_unit_id`),
  CONSTRAINT `fk_mra_employee` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mra_encounter_record_unit` FOREIGN KEY (`encounter_id`, `medical_record_id`, `business_unit_id`) REFERENCES `clinical_encounter` (`encounter_id`, `medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mra_record_unit` FOREIGN KEY (`medical_record_id`, `business_unit_id`) REFERENCES `medical_record` (`medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mra_user` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_mra_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Append-only post-finalization clinical addenda ledger (UTC timestamps; no updates or deletes).';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `medical_record_revision`
--

DROP TABLE IF EXISTS `medical_record_revision`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medical_record_revision` (
  `revision_id` int unsigned NOT NULL AUTO_INCREMENT,
  `medical_record_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `encounter_id` int unsigned DEFAULT NULL,
  `revision_number` int unsigned NOT NULL,
  `event_type` enum('ASSESSMENT_TAB','FINALIZED','REVISED','POST_FINALIZATION_ADDENDUM','CLOSED_INCOMPLETE','REOPENED') NOT NULL,
  `assessment_stage` enum('PRELIMINARY','INTERIM','CONFIRMED') DEFAULT NULL,
  `revision_reason` varchar(500) NOT NULL,
  `snapshot_json` json NOT NULL,
  `changed_fields_json` json DEFAULT NULL,
  `actor_employee_id` int unsigned DEFAULT NULL,
  `actor_user_id` int unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`revision_id`),
  UNIQUE KEY `uq_mrr_record_rev` (`medical_record_id`,`revision_number`),
  KEY `idx_mrr_record_created` (`medical_record_id`,`created_at`),
  KEY `fk_mrr_actor_user` (`actor_user_id`),
  KEY `fk_mrr_actor_emp_unit` (`actor_employee_id`,`business_unit_id`),
  KEY `idx_mrr_encounter_record_unit` (`encounter_id`,`medical_record_id`,`business_unit_id`),
  KEY `fk_mrr_record_unit` (`medical_record_id`,`business_unit_id`),
  CONSTRAINT `fk_mrr_actor_emp_unit` FOREIGN KEY (`actor_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mrr_actor_user` FOREIGN KEY (`actor_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mrr_encounter_record_unit` FOREIGN KEY (`encounter_id`, `medical_record_id`, `business_unit_id`) REFERENCES `clinical_encounter` (`encounter_id`, `medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mrr_record_unit` FOREIGN KEY (`medical_record_id`, `business_unit_id`) REFERENCES `medical_record` (`medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_mrr_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB AUTO_INCREMENT=110 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `medical_treatment`
--

DROP TABLE IF EXISTS `medical_treatment`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `medical_treatment` (
  `treatment_id` int unsigned NOT NULL AUTO_INCREMENT,
  `medical_record_id` int unsigned NOT NULL,
  `encounter_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '2',
  `pet_id` int unsigned NOT NULL,
  `treatment_type` enum('PROCEDURE','MEDICATION_ADMINISTERED','VACCINATION','FLUID_THERAPY','WOUND_CARE','DENTAL','SURGICAL','OTHER') NOT NULL DEFAULT 'PROCEDURE',
  `treatment_name` varchar(200) NOT NULL,
  `dosage_or_details` varchar(255) DEFAULT NULL,
  `route` varchar(80) DEFAULT NULL,
  `batch_lot_number` varchar(80) DEFAULT NULL,
  `status` enum('PLANNED','IN_PROGRESS','ADMINISTERED','DISCONTINUED') NOT NULL DEFAULT 'ADMINISTERED',
  `administered_by_employee_id` int unsigned DEFAULT NULL,
  `administered_at` datetime DEFAULT NULL,
  `clinical_notes` text,
  `owner_consent_logged` tinyint(1) NOT NULL DEFAULT '0',
  `is_locked` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`treatment_id`),
  KEY `idx_mt_record` (`medical_record_id`),
  KEY `idx_mt_pet` (`pet_id`),
  KEY `fk_mt_unit` (`business_unit_id`),
  KEY `fk_mt_admin_emp_unit` (`administered_by_employee_id`,`business_unit_id`),
  KEY `idx_mt_encounter_record_unit` (`encounter_id`,`medical_record_id`,`business_unit_id`),
  KEY `fk_mt_record_unit_pet` (`medical_record_id`,`business_unit_id`,`pet_id`),
  CONSTRAINT `fk_mt_admin_emp_unit` FOREIGN KEY (`administered_by_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mt_encounter_record_unit` FOREIGN KEY (`encounter_id`, `medical_record_id`, `business_unit_id`) REFERENCES `clinical_encounter` (`encounter_id`, `medical_record_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mt_pet` FOREIGN KEY (`pet_id`) REFERENCES `pet` (`pet_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_mt_record_unit_pet` FOREIGN KEY (`medical_record_id`, `business_unit_id`, `pet_id`) REFERENCES `medical_record` (`medical_record_id`, `business_unit_id`, `pet_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mt_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_mt_vet_unit` CHECK ((`business_unit_id` = 2))
) ENGINE=InnoDB AUTO_INCREMENT=66 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mig_036_grooming_account_role_backup`
--

DROP TABLE IF EXISTS `mig_036_grooming_account_role_backup`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mig_036_grooming_account_role_backup` (
  `backup_id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_account_id` int unsigned NOT NULL,
  `role_id` int unsigned NOT NULL,
  `role_name` varchar(100) NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `original_created_at` timestamp NOT NULL,
  `migrated_at` datetime NOT NULL,
  PRIMARY KEY (`backup_id`),
  UNIQUE KEY `uq_mig036_ar_orig` (`user_account_id`,`role_id`,`business_unit_id`),
  KEY `idx_mig036_ar_unit_user` (`business_unit_id`,`user_account_id`),
  KEY `fk_mig036_ar_role` (`role_id`),
  CONSTRAINT `fk_mig036_ar_role` FOREIGN KEY (`role_id`) REFERENCES `role` (`role_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mig036_ar_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mig036_ar_user` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mig_036_grooming_invitation_role_backup`
--

DROP TABLE IF EXISTS `mig_036_grooming_invitation_role_backup`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mig_036_grooming_invitation_role_backup` (
  `backup_id` int unsigned NOT NULL AUTO_INCREMENT,
  `invitation_id` bigint unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `role_id` int unsigned NOT NULL,
  `role_name` varchar(100) NOT NULL,
  `migrated_at` datetime NOT NULL,
  PRIMARY KEY (`backup_id`),
  UNIQUE KEY `uq_mig036_eir_orig` (`invitation_id`,`role_id`),
  KEY `idx_mig036_eir_unit_inv` (`business_unit_id`,`invitation_id`),
  KEY `fk_mig036_eir_role` (`role_id`),
  CONSTRAINT `fk_mig036_eir_inv` FOREIGN KEY (`invitation_id`) REFERENCES `employee_invitation` (`invitation_id`) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT `fk_mig036_eir_role` FOREIGN KEY (`role_id`) REFERENCES `role` (`role_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_mig036_eir_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mig_036_ownership_manifest`
--

DROP TABLE IF EXISTS `mig_036_ownership_manifest`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mig_036_ownership_manifest` (
  `object_type` varchar(40) NOT NULL,
  `object_key` varchar(128) NOT NULL,
  `created_by_mig_036` tinyint(1) NOT NULL,
  `recorded_at` datetime NOT NULL,
  PRIMARY KEY (`object_type`,`object_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `online_order_remittance_receipt`
--

DROP TABLE IF EXISTS `online_order_remittance_receipt`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `online_order_remittance_receipt` (
  `receipt_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int unsigned NOT NULL,
  `payment_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `acknowledged_by_employee_id` int unsigned NOT NULL,
  `acknowledged_by_user_account_id` int unsigned NOT NULL,
  `acknowledged_at` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`receipt_id`),
  UNIQUE KEY `uk_online_remit_receipt_order` (`order_id`),
  UNIQUE KEY `uk_online_remit_receipt_payment` (`payment_id`),
  KEY `idx_online_remit_receipt_bu_time` (`business_unit_id`,`acknowledged_at`),
  KEY `idx_online_remit_receipt_emp` (`acknowledged_by_employee_id`),
  KEY `idx_online_remit_receipt_user` (`acknowledged_by_user_account_id`),
  KEY `fk_online_remit_receipt_order_bu` (`order_id`,`business_unit_id`),
  KEY `fk_online_remit_receipt_payment_order` (`payment_id`,`order_id`),
  CONSTRAINT `fk_online_remit_receipt_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_online_remit_receipt_emp` FOREIGN KEY (`acknowledged_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_online_remit_receipt_order_bu` FOREIGN KEY (`order_id`, `business_unit_id`) REFERENCES `customer_order` (`order_id`, `business_unit_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_online_remit_receipt_payment_order` FOREIGN KEY (`payment_id`, `order_id`) REFERENCES `payment` (`payment_id`, `order_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_online_remit_receipt_user` FOREIGN KEY (`acknowledged_by_user_account_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `online_payment_session`
--

DROP TABLE IF EXISTS `online_payment_session`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `online_payment_session` (
  `session_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `session_token` char(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `target_type` enum('order_attempt','appointment') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempt_id` bigint unsigned DEFAULT NULL,
  `appointment_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `payment_method` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `provider_name` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `provider_session_id` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `provider_payment_id` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `amount` decimal(12,2) NOT NULL,
  `currency` char(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PHP',
  `session_status` enum('pending','completed','expired','cancelled','failed') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `active_target_guard` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (if((`session_status` = _utf8mb4'pending'),concat(`target_type`,_utf8mb4':',coalesce(`attempt_id`,`appointment_id`)),NULL)) VIRTUAL,
  `page_loaded_at` datetime DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `consumed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`session_id`),
  UNIQUE KEY `uk_ops_session_token` (`session_token`),
  UNIQUE KEY `uk_ops_provider_session` (`provider_session_id`),
  UNIQUE KEY `uk_ops_provider_payment` (`provider_payment_id`),
  UNIQUE KEY `uk_ops_active_target` (`active_target_guard`),
  KEY `idx_ops_customer_status` (`customer_id`,`session_status`),
  KEY `idx_ops_status_expires` (`session_status`,`expires_at`),
  KEY `idx_ops_unit_target` (`business_unit_id`,`target_type`,`session_status`),
  KEY `fk_ops_attempt` (`attempt_id`),
  KEY `fk_ops_appointment` (`appointment_id`),
  CONSTRAINT `fk_ops_appointment` FOREIGN KEY (`appointment_id`) REFERENCES `appointment` (`appointment_id`),
  CONSTRAINT `fk_ops_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `checkout_attempt` (`attempt_id`),
  CONSTRAINT `fk_ops_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `fk_ops_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `chk_ops_amount_positive` CHECK ((`amount` > 0)),
  CONSTRAINT `chk_ops_consumed_state` CHECK (((`consumed_at` is null) or (`session_status` = _utf8mb4'completed'))),
  CONSTRAINT `chk_ops_expiry_window` CHECK ((`expires_at` > `created_at`)),
  CONSTRAINT `chk_ops_single_target` CHECK ((((`target_type` = _utf8mb4'order_attempt') and (`attempt_id` is not null) and (`appointment_id` is null)) or ((`target_type` = _utf8mb4'appointment') and (`appointment_id` is not null) and (`attempt_id` is null))))
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `operating_hours`
--

DROP TABLE IF EXISTS `operating_hours`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `operating_hours` (
  `hours_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `day_of_week` tinyint unsigned NOT NULL,
  `day_name` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_open` tinyint(1) NOT NULL DEFAULT '1',
  `open_time` time DEFAULT '08:00:00',
  `close_time` time DEFAULT '19:00:00',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`hours_id`),
  UNIQUE KEY `uq_unit_day` (`business_unit_id`,`day_of_week`),
  CONSTRAINT `operating_hours_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=190 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `order_item`
--

DROP TABLE IF EXISTS `order_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_item` (
  `order_item_id` int unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int unsigned NOT NULL,
  `business_product_id` int unsigned NOT NULL,
  `quantity` int NOT NULL,
  `unit_price` decimal(10,2) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`order_item_id`),
  KEY `order_id` (`order_id`),
  KEY `business_product_id` (`business_product_id`),
  CONSTRAINT `order_item_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `customer_order` (`order_id`),
  CONSTRAINT `order_item_ibfk_2` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=961 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `otp_verification`
--

DROP TABLE IF EXISTS `otp_verification`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `otp_verification` (
  `otp_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `service_type` enum('gcash','maya') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `mobile_number` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `otp_hash` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` datetime NOT NULL,
  `is_verified` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`otp_id`),
  KEY `business_unit_id` (`business_unit_id`),
  CONSTRAINT `otp_verification_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `payment`
--

DROP TABLE IF EXISTS `payment`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment` (
  `payment_id` int unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int unsigned DEFAULT NULL,
  `sale_id` int unsigned DEFAULT NULL,
  `order_id` int unsigned DEFAULT NULL,
  `attempt_id` bigint unsigned DEFAULT NULL,
  `original_payment_id` int unsigned DEFAULT NULL,
  `payment_type` enum('payment','refund') NOT NULL DEFAULT 'payment',
  `amount` decimal(12,2) NOT NULL,
  `payment_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `payment_method` varchar(50) NOT NULL DEFAULT 'cash',
  `payment_status` enum('pending','completed','failed','refunded') NOT NULL DEFAULT 'pending',
  `provider_name` varchar(50) DEFAULT NULL,
  `provider_payment_id` varchar(191) DEFAULT NULL,
  `collection_channel` enum('courier_cod','in_store_pickup','online_gateway','in_store_pos') DEFAULT NULL,
  `collected_by_employee_id` int unsigned DEFAULT NULL,
  `collected_at` datetime DEFAULT NULL,
  `refund_request_id` int unsigned DEFAULT NULL,
  `refund_execution_notes` varchar(255) DEFAULT NULL,
  `active_refund_request_key` int unsigned GENERATED ALWAYS AS (if(((`payment_type` = _utf8mb4'refund') and (`payment_status` in (_utf8mb4'pending',_utf8mb4'completed'))),`refund_request_id`,NULL)) VIRTUAL,
  `completed_provider_ref` varchar(255) GENERATED ALWAYS AS (if(((`payment_type` = _utf8mb4'payment') and (`payment_status` in (_utf8mb4'completed',_utf8mb4'refunded')) and (`provider_name` is not null) and (`provider_payment_id` is not null)),concat(`provider_name`,_utf8mb4':',`provider_payment_id`),NULL)) VIRTUAL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`payment_id`),
  UNIQUE KEY `uk_payment_id_order` (`payment_id`,`order_id`),
  UNIQUE KEY `uk_payment_completed_provider_ref` (`completed_provider_ref`),
  UNIQUE KEY `uk_payment_active_refund_request` (`active_refund_request_key`),
  KEY `invoice_id` (`invoice_id`),
  KEY `sale_id` (`sale_id`),
  KEY `original_payment_id` (`original_payment_id`),
  KEY `idx_payment_attempt` (`attempt_id`),
  KEY `idx_payment_provider_ref` (`provider_name`,`provider_payment_id`,`payment_type`),
  KEY `fk_payment_collected_emp` (`collected_by_employee_id`),
  KEY `fk_payment_refund_request` (`refund_request_id`),
  KEY `idx_payment_order_type_status` (`order_id`,`payment_type`,`payment_status`),
  KEY `idx_payment_collection` (`collection_channel`,`collected_at`),
  CONSTRAINT `fk_payment_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `checkout_attempt` (`attempt_id`),
  CONSTRAINT `fk_payment_collected_emp` FOREIGN KEY (`collected_by_employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `fk_payment_refund_request` FOREIGN KEY (`refund_request_id`) REFERENCES `refund_request` (`refund_request_id`),
  CONSTRAINT `payment_ibfk_1` FOREIGN KEY (`invoice_id`) REFERENCES `service_invoice` (`invoice_id`),
  CONSTRAINT `payment_ibfk_2` FOREIGN KEY (`sale_id`) REFERENCES `sale` (`sale_id`),
  CONSTRAINT `payment_ibfk_3` FOREIGN KEY (`order_id`) REFERENCES `customer_order` (`order_id`),
  CONSTRAINT `payment_ibfk_4` FOREIGN KEY (`original_payment_id`) REFERENCES `payment` (`payment_id`),
  CONSTRAINT `chk_payment_amount_positive` CHECK ((`amount` > 0)),
  CONSTRAINT `chk_payment_channel_context` CHECK (((`collection_channel` is null) or ((`collection_channel` = _utf8mb4'courier_cod') and (`order_id` is not null) and (`sale_id` is null) and (`invoice_id` is null) and (lower(`payment_method`) in (_utf8mb4'cod',_utf8mb4'cash'))) or ((`collection_channel` = _utf8mb4'in_store_pickup') and (`order_id` is not null) and (`sale_id` is null) and (`invoice_id` is null)) or ((`collection_channel` = _utf8mb4'in_store_pos') and (`sale_id` is not null) and (`order_id` is null) and (`invoice_id` is null)) or ((`collection_channel` = _utf8mb4'online_gateway') and (`provider_name` is not null) and (`provider_payment_id` is not null)))),
  CONSTRAINT `chk_payment_collected_status` CHECK (((`collected_at` is null) or ((`payment_type` = _utf8mb4'payment') and (`payment_status` in (_utf8mb4'completed',_utf8mb4'refunded'))))),
  CONSTRAINT `chk_payment_collection_requires_collected_state` CHECK ((((`collection_channel` is null) and (`collected_at` is null) and (`collected_by_employee_id` is null)) or ((`payment_type` = _utf8mb4'payment') and (`payment_status` in (_utf8mb4'completed',_utf8mb4'refunded'))))),
  CONSTRAINT `chk_payment_collection_tuple` CHECK ((((`collection_channel` is null) and (`collected_at` is null) and (`collected_by_employee_id` is null)) or ((`collection_channel` in (_utf8mb4'courier_cod',_utf8mb4'in_store_pickup',_utf8mb4'in_store_pos')) and (`collected_at` is not null) and (`collected_by_employee_id` is not null)) or ((`collection_channel` = _utf8mb4'online_gateway') and (`collected_at` is not null) and (`collected_by_employee_id` is null)))),
  CONSTRAINT `chk_payment_courier_cod_status` CHECK (((`collection_channel` is null) or (`collection_channel` <> _utf8mb4'courier_cod') or ((`payment_type` = _utf8mb4'payment') and (`payment_status` in (_utf8mb4'completed',_utf8mb4'refunded'))))),
  CONSTRAINT `chk_payment_refund_parent` CHECK (((`payment_type` <> _utf8mb4'refund') or (`original_payment_id` is not null))),
  CONSTRAINT `chk_payment_refund_req_type` CHECK (((`refund_request_id` is null) or (`payment_type` = _utf8mb4'refund'))),
  CONSTRAINT `chk_payment_regular_no_parent` CHECK (((`payment_type` <> _utf8mb4'payment') or (`original_payment_id` is null)))
) ENGINE=InnoDB AUTO_INCREMENT=975 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `payment_reconciliation`
--

DROP TABLE IF EXISTS `payment_reconciliation`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_reconciliation` (
  `reconciliation_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `attempt_id` bigint unsigned NOT NULL,
  `hold_id` bigint unsigned DEFAULT NULL,
  `payment_id` int unsigned DEFAULT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `provider_name` varchar(50) DEFAULT NULL,
  `provider_payment_id` varchar(191) DEFAULT NULL,
  `captured_amount` decimal(12,2) NOT NULL,
  `reconciliation_status` enum('pending_review','resolved_order_created','resolved_refunded','dismissed') NOT NULL DEFAULT 'pending_review',
  `reason` varchar(255) NOT NULL,
  `resolved_order_id` int unsigned DEFAULT NULL,
  `resolved_by_user_id` int unsigned DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `resolution_notes` text,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`reconciliation_id`),
  UNIQUE KEY `uk_pay_recon_attempt` (`attempt_id`),
  KEY `idx_pay_recon_bu_status` (`business_unit_id`,`reconciliation_status`),
  KEY `fk_pay_recon_hold` (`hold_id`),
  KEY `fk_pay_recon_payment` (`payment_id`),
  KEY `fk_pay_recon_customer` (`customer_id`),
  KEY `fk_pay_recon_order` (`resolved_order_id`),
  KEY `fk_pay_recon_user` (`resolved_by_user_id`),
  CONSTRAINT `fk_pay_recon_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `checkout_attempt` (`attempt_id`),
  CONSTRAINT `fk_pay_recon_bu` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `fk_pay_recon_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `fk_pay_recon_hold` FOREIGN KEY (`hold_id`) REFERENCES `inventory_hold` (`hold_id`),
  CONSTRAINT `fk_pay_recon_order` FOREIGN KEY (`resolved_order_id`) REFERENCES `customer_order` (`order_id`),
  CONSTRAINT `fk_pay_recon_payment` FOREIGN KEY (`payment_id`) REFERENCES `payment` (`payment_id`),
  CONSTRAINT `fk_pay_recon_user` FOREIGN KEY (`resolved_by_user_id`) REFERENCES `user_account` (`user_account_id`)
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `payment_webhook_event`
--

DROP TABLE IF EXISTS `payment_webhook_event`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_webhook_event` (
  `event_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `provider_name` varchar(50) NOT NULL,
  `provider_event_id` varchar(191) NOT NULL,
  `provider_payment_id` varchar(191) DEFAULT NULL,
  `attempt_id` bigint unsigned DEFAULT NULL,
  `event_type` varchar(80) NOT NULL,
  `processing_status` enum('received','processed','ignored_duplicate','reconciliation_required','failed') NOT NULL DEFAULT 'received',
  `payload_json` mediumtext,
  `processing_notes` varchar(255) DEFAULT NULL,
  `processed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`event_id`),
  UNIQUE KEY `uk_pay_webhook_provider_event` (`provider_name`,`provider_event_id`),
  KEY `idx_pay_webhook_attempt` (`attempt_id`),
  KEY `idx_pay_webhook_payment` (`provider_name`,`provider_payment_id`),
  CONSTRAINT `fk_pay_webhook_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `checkout_attempt` (`attempt_id`)
) ENGINE=InnoDB AUTO_INCREMENT=52 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `performed_service`
--

DROP TABLE IF EXISTS `performed_service`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `performed_service` (
  `performed_service_id` int unsigned NOT NULL AUTO_INCREMENT,
  `requested_pet_service_id` int unsigned DEFAULT NULL,
  `appointment_pet_id` int unsigned NOT NULL,
  `service_id` int unsigned NOT NULL,
  `performed_price` decimal(10,2) NOT NULL,
  `quantity` int NOT NULL DEFAULT '1',
  `performed_status` enum('pending','in_progress','completed','cancelled') NOT NULL DEFAULT 'pending',
  `performer_employee_id` int unsigned DEFAULT NULL,
  `notes` text,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`performed_service_id`),
  UNIQUE KEY `uq_ps_id_appt_pet` (`performed_service_id`,`appointment_pet_id`),
  KEY `requested_pet_service_id` (`requested_pet_service_id`),
  KEY `appointment_pet_id` (`appointment_pet_id`),
  KEY `service_id` (`service_id`),
  KEY `performer_employee_id` (`performer_employee_id`),
  CONSTRAINT `performed_service_ibfk_1` FOREIGN KEY (`requested_pet_service_id`) REFERENCES `requested_pet_service` (`requested_pet_service_id`),
  CONSTRAINT `performed_service_ibfk_2` FOREIGN KEY (`appointment_pet_id`) REFERENCES `appointment_pet` (`appointment_pet_id`),
  CONSTRAINT `performed_service_ibfk_3` FOREIGN KEY (`service_id`) REFERENCES `service` (`service_id`),
  CONSTRAINT `performed_service_ibfk_4` FOREIGN KEY (`performer_employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB AUTO_INCREMENT=108 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `performed_service_progress_log`
--

DROP TABLE IF EXISTS `performed_service_progress_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `performed_service_progress_log` (
  `progress_log_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `performed_service_id` int unsigned NOT NULL,
  `appointment_pet_id` int unsigned NOT NULL,
  `appointment_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL DEFAULT '3',
  `previous_status` enum('pending','in_progress','completed','cancelled') DEFAULT NULL,
  `new_status` enum('pending','in_progress','completed','cancelled') NOT NULL,
  `actor_user_id` int unsigned NOT NULL,
  `actor_employee_id` int unsigned DEFAULT NULL,
  `actor_position_snapshot` varchar(100) DEFAULT NULL,
  `is_correction` tinyint(1) NOT NULL DEFAULT '0',
  `correction_reason` varchar(500) DEFAULT NULL,
  `notes` text,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`progress_log_id`),
  KEY `idx_pspl_ps_created` (`performed_service_id`,`created_at`,`progress_log_id`),
  KEY `idx_pspl_appt_unit_created` (`appointment_id`,`business_unit_id`,`created_at`),
  KEY `idx_pspl_unit_emp_created` (`business_unit_id`,`actor_employee_id`,`created_at`),
  KEY `idx_pspl_actor_user` (`actor_user_id`),
  KEY `fk_pspl_ps_appt_pet` (`performed_service_id`,`appointment_pet_id`),
  KEY `fk_pspl_appt_pet_appt` (`appointment_pet_id`,`appointment_id`),
  KEY `fk_pspl_actor_emp_unit` (`actor_employee_id`,`business_unit_id`),
  CONSTRAINT `fk_pspl_actor_emp_unit` FOREIGN KEY (`actor_employee_id`, `business_unit_id`) REFERENCES `employee` (`employee_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_pspl_actor_user` FOREIGN KEY (`actor_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_pspl_appt_pet_appt` FOREIGN KEY (`appointment_pet_id`, `appointment_id`) REFERENCES `appointment_pet` (`appointment_pet_id`, `appointment_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_pspl_appt_unit` FOREIGN KEY (`appointment_id`, `business_unit_id`) REFERENCES `appointment` (`appointment_id`, `business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_pspl_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_pspl_ps_appt_pet` FOREIGN KEY (`performed_service_id`, `appointment_pet_id`) REFERENCES `performed_service` (`performed_service_id`, `appointment_pet_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_pspl_correction_reason` CHECK (((`is_correction` = 0) or ((`is_correction` = 1) and (`correction_reason` is not null) and (char_length(trim(`correction_reason`)) > 0))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Append-only at application layer; corrections insert new rows rather than editing prior transitions.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `permission`
--

DROP TABLE IF EXISTS `permission`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `permission` (
  `permission_id` int unsigned NOT NULL AUTO_INCREMENT,
  `permission_code` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`permission_id`),
  UNIQUE KEY `permission_code` (`permission_code`)
) ENGINE=InnoDB AUTO_INCREMENT=53 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pet`
--

DROP TABLE IF EXISTS `pet`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pet` (
  `pet_id` int unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int unsigned NOT NULL,
  `pet_name` varchar(100) NOT NULL,
  `species` varchar(50) NOT NULL,
  `breed` varchar(100) DEFAULT NULL,
  `sex` enum('male','female','unknown') NOT NULL DEFAULT 'unknown',
  `date_of_birth` date DEFAULT NULL,
  `weight_kg` decimal(6,2) DEFAULT NULL,
  `color_markings` varchar(255) DEFAULT NULL,
  `image_url` varchar(255) DEFAULT NULL,
  `notes` text,
  `pet_status` enum('active','inactive','deceased') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`pet_id`),
  UNIQUE KEY `uq_pet_id_customer` (`pet_id`,`customer_id`),
  KEY `customer_id` (`customer_id`),
  CONSTRAINT `pet_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`)
) ENGINE=InnoDB AUTO_INCREMENT=140 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product`
--

DROP TABLE IF EXISTS `product`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product` (
  `product_id` int unsigned NOT NULL AUTO_INCREMENT,
  `product_name` varchar(200) NOT NULL,
  `description` text,
  `product_category` varchar(100) DEFAULT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `image_url` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=527 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `purchase_order`
--

DROP TABLE IF EXISTS `purchase_order`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_order` (
  `purchase_order_id` int unsigned NOT NULL AUTO_INCREMENT,
  `po_number` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `supplier_name` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `contact_person` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `supplier_email` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `supplier_phone` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `order_date` datetime NOT NULL,
  `po_status` enum('Draft','Ordered','Partially Received','Fully Received','Cancelled') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Ordered',
  `created_by_employee_id` int unsigned NOT NULL,
  `total_cost` decimal(12,2) NOT NULL DEFAULT '0.00',
  `notes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`purchase_order_id`),
  UNIQUE KEY `po_number` (`po_number`),
  KEY `business_unit_id` (`business_unit_id`),
  KEY `created_by_employee_id` (`created_by_employee_id`),
  CONSTRAINT `purchase_order_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `purchase_order_ibfk_2` FOREIGN KEY (`created_by_employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `purchase_order_item`
--

DROP TABLE IF EXISTS `purchase_order_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_order_item` (
  `po_item_id` int unsigned NOT NULL AUTO_INCREMENT,
  `purchase_order_id` int unsigned NOT NULL,
  `business_product_id` int unsigned NOT NULL,
  `quantity_ordered` int NOT NULL,
  `quantity_received` int NOT NULL DEFAULT '0',
  `unit_cost` decimal(10,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`po_item_id`),
  KEY `purchase_order_id` (`purchase_order_id`),
  KEY `business_product_id` (`business_product_id`),
  CONSTRAINT `purchase_order_item_ibfk_1` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_order` (`purchase_order_id`) ON DELETE CASCADE,
  CONSTRAINT `purchase_order_item_ibfk_2` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `purchase_order_request`
--

DROP TABLE IF EXISTS `purchase_order_request`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_order_request` (
  `request_id` int unsigned NOT NULL AUTO_INCREMENT,
  `request_number` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `requested_by_employee_id` int unsigned NOT NULL,
  `request_date` datetime NOT NULL,
  `reason` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `priority` enum('Low','Medium','High','Urgent') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Medium',
  `needed_by_date` date DEFAULT NULL,
  `notes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `request_status` enum('Pending','Approved','Rejected','Fulfilled') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Pending',
  `reviewed_by_employee_id` int unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_notes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`request_id`),
  UNIQUE KEY `request_number` (`request_number`),
  KEY `business_unit_id` (`business_unit_id`),
  KEY `requested_by_employee_id` (`requested_by_employee_id`),
  KEY `reviewed_by_employee_id` (`reviewed_by_employee_id`),
  CONSTRAINT `purchase_order_request_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `purchase_order_request_ibfk_2` FOREIGN KEY (`requested_by_employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `purchase_order_request_ibfk_3` FOREIGN KEY (`reviewed_by_employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `purchase_order_request_item`
--

DROP TABLE IF EXISTS `purchase_order_request_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_order_request_item` (
  `request_item_id` int unsigned NOT NULL AUTO_INCREMENT,
  `request_id` int unsigned NOT NULL,
  `business_product_id` int unsigned NOT NULL,
  `quantity_requested` int NOT NULL,
  `notes` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`request_item_id`),
  KEY `request_id` (`request_id`),
  KEY `business_product_id` (`business_product_id`),
  CONSTRAINT `purchase_order_request_item_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `purchase_order_request` (`request_id`) ON DELETE CASCADE,
  CONSTRAINT `purchase_order_request_item_ibfk_2` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `refund_request`
--

DROP TABLE IF EXISTS `refund_request`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `refund_request` (
  `refund_request_id` int unsigned NOT NULL AUTO_INCREMENT,
  `refund_reference` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `order_id` int unsigned DEFAULT NULL,
  `sale_id` int unsigned DEFAULT NULL,
  `payment_id` int unsigned DEFAULT NULL,
  `channel` enum('online','walkin') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'online',
  `requested_amount` decimal(12,2) NOT NULL,
  `approved_amount` decimal(12,2) DEFAULT NULL,
  `customer_reason` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `supporting_evidence` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `request_status` enum('pending','approved','rejected') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `decided_by_employee_id` int unsigned DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `rejection_reason` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`refund_request_id`),
  UNIQUE KEY `refund_reference` (`refund_reference`),
  KEY `business_unit_id` (`business_unit_id`),
  KEY `customer_id` (`customer_id`),
  KEY `order_id` (`order_id`),
  KEY `sale_id` (`sale_id`),
  KEY `payment_id` (`payment_id`),
  KEY `decided_by_employee_id` (`decided_by_employee_id`),
  CONSTRAINT `refund_request_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `refund_request_ibfk_2` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `refund_request_ibfk_3` FOREIGN KEY (`order_id`) REFERENCES `customer_order` (`order_id`),
  CONSTRAINT `refund_request_ibfk_4` FOREIGN KEY (`sale_id`) REFERENCES `sale` (`sale_id`),
  CONSTRAINT `refund_request_ibfk_5` FOREIGN KEY (`payment_id`) REFERENCES `payment` (`payment_id`),
  CONSTRAINT `refund_request_ibfk_6` FOREIGN KEY (`decided_by_employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `chk_refund_req_amount_positive` CHECK ((`requested_amount` > 0)),
  CONSTRAINT `chk_refund_req_approved_bounds` CHECK (((`approved_amount` is null) or ((`approved_amount` > 0) and (`approved_amount` <= `requested_amount`))))
) ENGINE=InnoDB AUTO_INCREMENT=86 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `requested_pet_service`
--

DROP TABLE IF EXISTS `requested_pet_service`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `requested_pet_service` (
  `requested_pet_service_id` int unsigned NOT NULL AUTO_INCREMENT,
  `appointment_pet_id` int unsigned NOT NULL,
  `service_id` int unsigned NOT NULL,
  `requested_price` decimal(10,2) NOT NULL,
  `request_status` enum('pending','approved','declined') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`requested_pet_service_id`),
  UNIQUE KEY `uk_pet_service` (`appointment_pet_id`,`service_id`),
  KEY `service_id` (`service_id`),
  CONSTRAINT `requested_pet_service_ibfk_1` FOREIGN KEY (`appointment_pet_id`) REFERENCES `appointment_pet` (`appointment_pet_id`),
  CONSTRAINT `requested_pet_service_ibfk_2` FOREIGN KEY (`service_id`) REFERENCES `service` (`service_id`)
) ENGINE=InnoDB AUTO_INCREMENT=79 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `rider_application`
--

DROP TABLE IF EXISTS `rider_application`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `rider_application` (
  `application_id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `first_name` varchar(100) DEFAULT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) DEFAULT NULL,
  `phone_number` varchar(30) DEFAULT NULL,
  `license_number` varchar(60) DEFAULT NULL,
  `vehicle_type` varchar(60) DEFAULT NULL,
  `plate_number` varchar(30) DEFAULT NULL,
  `license_image_path` varchar(255) DEFAULT NULL,
  `notes` text,
  `status` enum('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `reviewed_by_user_id` int unsigned DEFAULT NULL,
  `review_notes` text,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reviewed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`application_id`),
  KEY `idx_rider_app_user_status` (`user_id`,`status`,`created_at`),
  KEY `idx_rider_app_status_created` (`status`,`created_at`),
  KEY `fk_rider_app_reviewer` (`reviewed_by_user_id`),
  CONSTRAINT `fk_rider_app_reviewer` FOREIGN KEY (`reviewed_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_rider_app_user` FOREIGN KEY (`user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `role`
--

DROP TABLE IF EXISTS `role`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `role` (
  `role_id` int unsigned NOT NULL AUTO_INCREMENT,
  `role_name` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`role_id`),
  UNIQUE KEY `role_name` (`role_name`)
) ENGINE=InnoDB AUTO_INCREMENT=99 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `role_permission`
--

DROP TABLE IF EXISTS `role_permission`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_permission` (
  `role_id` int unsigned NOT NULL,
  `permission_id` int unsigned NOT NULL,
  PRIMARY KEY (`role_id`,`permission_id`),
  KEY `permission_id` (`permission_id`),
  CONSTRAINT `role_permission_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `role` (`role_id`),
  CONSTRAINT `role_permission_ibfk_2` FOREIGN KEY (`permission_id`) REFERENCES `permission` (`permission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sale`
--

DROP TABLE IF EXISTS `sale`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sale` (
  `sale_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `branch_id` int unsigned NOT NULL,
  `customer_id` int unsigned DEFAULT NULL,
  `employee_id` int unsigned NOT NULL,
  `sale_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `total_amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `sale_status` enum('completed','voided') NOT NULL DEFAULT 'completed',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`sale_id`),
  KEY `business_unit_id` (`business_unit_id`),
  KEY `branch_id` (`branch_id`),
  KEY `customer_id` (`customer_id`),
  KEY `employee_id` (`employee_id`),
  CONSTRAINT `sale_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `sale_ibfk_2` FOREIGN KEY (`branch_id`) REFERENCES `branch` (`branch_id`),
  CONSTRAINT `sale_ibfk_3` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `sale_ibfk_4` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB AUTO_INCREMENT=167 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sale_item`
--

DROP TABLE IF EXISTS `sale_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sale_item` (
  `sale_item_id` int unsigned NOT NULL AUTO_INCREMENT,
  `sale_id` int unsigned NOT NULL,
  `business_product_id` int unsigned NOT NULL,
  `quantity` int NOT NULL,
  `unit_price` decimal(10,2) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`sale_item_id`),
  KEY `sale_id` (`sale_id`),
  KEY `business_product_id` (`business_product_id`),
  CONSTRAINT `sale_item_ibfk_1` FOREIGN KEY (`sale_id`) REFERENCES `sale` (`sale_id`),
  CONSTRAINT `sale_item_ibfk_2` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=204 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `schema_migrations`
--

DROP TABLE IF EXISTS `schema_migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `schema_migrations` (
  `filename` varchar(255) NOT NULL,
  `applied_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `service`
--

DROP TABLE IF EXISTS `service`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `service` (
  `service_id` int unsigned NOT NULL AUTO_INCREMENT,
  `service_name` varchar(200) NOT NULL,
  `service_category` enum('medical','grooming') NOT NULL,
  `requires_veterinarian` tinyint(1) NOT NULL DEFAULT '1',
  `grooming_category` enum('Bathing & Brushing','Styling','Wellness','Specialized') DEFAULT NULL,
  `description` text,
  `base_price` decimal(10,2) NOT NULL,
  `estimated_duration_minutes` int NOT NULL DEFAULT '30',
  `additional_duration_rate` decimal(10,2) NOT NULL DEFAULT '0.00',
  `additional_employee_fee` decimal(10,2) NOT NULL DEFAULT '0.00',
  `service_status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`service_id`)
) ENGINE=InnoDB AUTO_INCREMENT=31 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `service_invoice`
--

DROP TABLE IF EXISTS `service_invoice`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `service_invoice` (
  `invoice_id` int unsigned NOT NULL AUTO_INCREMENT,
  `appointment_id` int unsigned NOT NULL,
  `invoice_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `total_amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `invoice_status` enum('draft','issued','paid','cancelled') NOT NULL DEFAULT 'draft',
  `billed_by_employee_id` int unsigned DEFAULT NULL,
  `is_waived` tinyint(1) NOT NULL DEFAULT '0',
  `waiver_reason` varchar(255) DEFAULT NULL,
  `services_subtotal` decimal(10,2) NOT NULL DEFAULT '0.00',
  `medications_subtotal` decimal(10,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`invoice_id`),
  UNIQUE KEY `appointment_id` (`appointment_id`),
  KEY `idx_si_billed_by` (`billed_by_employee_id`),
  CONSTRAINT `fk_si_billed_by_employee` FOREIGN KEY (`billed_by_employee_id`) REFERENCES `employee` (`employee_id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `service_invoice_ibfk_1` FOREIGN KEY (`appointment_id`) REFERENCES `appointment` (`appointment_id`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `stock_adjustment`
--

DROP TABLE IF EXISTS `stock_adjustment`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_adjustment` (
  `adjustment_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `business_product_id` int unsigned NOT NULL,
  `employee_id` int unsigned NOT NULL,
  `adjustment_type` enum('increase','decrease') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `quantity_change` int NOT NULL,
  `previous_on_hand` int NOT NULL,
  `new_on_hand` int NOT NULL,
  `reason` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `related_reference` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`adjustment_id`),
  KEY `business_unit_id` (`business_unit_id`),
  KEY `business_product_id` (`business_product_id`),
  KEY `employee_id` (`employee_id`),
  CONSTRAINT `stock_adjustment_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `stock_adjustment_ibfk_2` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`),
  CONSTRAINT `stock_adjustment_ibfk_3` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `stock_receiving`
--

DROP TABLE IF EXISTS `stock_receiving`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_receiving` (
  `receiving_id` int unsigned NOT NULL AUTO_INCREMENT,
  `receiving_reference` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `purchase_order_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `employee_id` int unsigned NOT NULL,
  `receiving_date` datetime NOT NULL,
  `notes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`receiving_id`),
  UNIQUE KEY `receiving_reference` (`receiving_reference`),
  KEY `purchase_order_id` (`purchase_order_id`),
  KEY `business_unit_id` (`business_unit_id`),
  KEY `employee_id` (`employee_id`),
  CONSTRAINT `stock_receiving_ibfk_1` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_order` (`purchase_order_id`),
  CONSTRAINT `stock_receiving_ibfk_2` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `stock_receiving_ibfk_3` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `stock_receiving_item`
--

DROP TABLE IF EXISTS `stock_receiving_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_receiving_item` (
  `receiving_item_id` int unsigned NOT NULL AUTO_INCREMENT,
  `receiving_id` int unsigned NOT NULL,
  `po_item_id` int unsigned NOT NULL,
  `business_product_id` int unsigned NOT NULL,
  `quantity_received` int NOT NULL,
  `quantity_accepted` int NOT NULL,
  `quantity_rejected` int NOT NULL DEFAULT '0',
  `rejection_reason` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `notes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`receiving_item_id`),
  KEY `receiving_id` (`receiving_id`),
  KEY `po_item_id` (`po_item_id`),
  KEY `business_product_id` (`business_product_id`),
  CONSTRAINT `stock_receiving_item_ibfk_1` FOREIGN KEY (`receiving_id`) REFERENCES `stock_receiving` (`receiving_id`) ON DELETE CASCADE,
  CONSTRAINT `stock_receiving_item_ibfk_2` FOREIGN KEY (`po_item_id`) REFERENCES `purchase_order_item` (`po_item_id`),
  CONSTRAINT `stock_receiving_item_ibfk_3` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `user_account`
--

DROP TABLE IF EXISTS `user_account`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_account` (
  `user_account_id` int unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `username` varchar(100) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `account_status` enum('active','inactive','suspended') NOT NULL DEFAULT 'active',
  `is_super_admin` tinyint(1) NOT NULL DEFAULT '0',
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_account_id`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB AUTO_INCREMENT=1411 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `zamboanga_barangay`
--

DROP TABLE IF EXISTS `zamboanga_barangay`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `zamboanga_barangay` (
  `barangay_id` int unsigned NOT NULL AUTO_INCREMENT,
  `barangay_name` varchar(100) NOT NULL,
  `district` enum('District I','District II') NOT NULL,
  `latitude` decimal(9,6) NOT NULL,
  `longitude` decimal(9,6) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`barangay_id`),
  UNIQUE KEY `uk_zamboanga_barangay_name` (`barangay_name`),
  KEY `idx_zamboanga_barangay_district_active` (`district`,`is_active`,`barangay_name`),
  CONSTRAINT `chk_zb_is_active_bool` CHECK ((`is_active` in (0,1)))
) ENGINE=InnoDB AUTO_INCREMENT=36 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-16  1:42:44
