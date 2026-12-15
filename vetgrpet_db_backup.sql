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
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `account_role`
--

LOCK TABLES `account_role` WRITE;
/*!40000 ALTER TABLE `account_role` DISABLE KEYS */;
INSERT INTO `account_role` VALUES (1,2,10,2,'2026-11-13 11:26:39'),(2,3,8,3,'2026-11-13 11:26:39'),(3,4,8,2,'2026-11-13 11:26:39'),(4,5,8,1,'2026-11-13 11:26:39'),(5,6,11,2,'2026-11-13 11:26:39'),(6,7,9,3,'2026-11-13 11:26:39'),(7,7,4,3,'2026-11-13 11:26:39'),(8,7,5,3,'2026-11-13 11:26:39'),(16,13,6,1,'2026-11-13 11:26:40'),(17,14,7,1,'2026-11-13 11:26:40'),(18,15,7,2,'2026-11-13 11:26:40'),(19,16,7,3,'2026-11-13 11:26:40');
/*!40000 ALTER TABLE `account_role` ENABLE KEYS */;
UNLOCK TABLES;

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
  `preferred_date` date NOT NULL,
  `preferred_time` time DEFAULT NULL,
  `appointment_begin` datetime DEFAULT NULL,
  `appointment_end` datetime DEFAULT NULL,
  `notes` text,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`appointment_id`),
  KEY `business_unit_id` (`business_unit_id`),
  KEY `branch_id` (`branch_id`),
  KEY `customer_id` (`customer_id`),
  KEY `appointment_status_id` (`appointment_status_id`),
  CONSTRAINT `appointment_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `appointment_ibfk_2` FOREIGN KEY (`branch_id`) REFERENCES `branch` (`branch_id`),
  CONSTRAINT `appointment_ibfk_3` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `appointment_ibfk_4` FOREIGN KEY (`appointment_status_id`) REFERENCES `appointment_status` (`appointment_status_id`)
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `appointment`
--

LOCK TABLES `appointment` WRITE;
/*!40000 ALTER TABLE `appointment` DISABLE KEYS */;
INSERT INTO `appointment` VALUES (1,2,2,1,7,'medical','2026-11-09','09:00:00','2026-11-09 09:00:00','2026-11-09 09:30:00','[SAMPLE-VET-1] Routine wellness physical examination. Patient vital signs normal.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(2,2,2,2,7,'medical','2026-11-09','10:00:00','2026-11-09 10:00:00','2026-11-09 11:00:00','[SAMPLE-VET-2] Ultrasonic dental scaling and oral hygiene polish under light sedation.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(3,2,2,3,7,'medical','2026-11-09','10:50:00','2026-11-09 10:50:00','2026-11-09 11:10:00','[SAMPLE-VET-3] Annual core rabies and FVRCP booster vaccination visit.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(4,2,2,4,7,'medical','2026-11-10','09:30:00','2026-11-10 09:30:00','2026-11-10 10:00:00','[SAMPLE-VET-4] Comprehensive physical examination and wellness check.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(5,2,2,5,7,'medical','2026-11-10','10:45:00','2026-11-10 10:45:00','2026-11-10 11:20:00','[SAMPLE-VET-5] Diagnostic blood chemistry panel and complete blood count.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(6,2,2,1,6,'medical','2026-11-10','11:10:00','2026-11-10 11:10:00','2026-11-10 11:30:00','[SAMPLE-VET-6] Feline core vaccination booster and temperature check.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(7,2,2,2,3,'medical','2026-11-10','14:00:00','2026-11-10 14:00:00','2026-11-10 15:00:00','[SAMPLE-VET-7] Scheduled comprehensive dental check and prophylaxis.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(8,2,2,3,3,'medical','2026-11-10','14:50:00','2026-11-10 14:50:00','2026-11-10 15:05:00','[SAMPLE-VET-8] Microchip implantation and registration confirmation.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(9,2,2,1,3,'medical','2026-11-11','09:00:00','2026-11-11 09:00:00','2026-11-11 09:30:00','[SAMPLE-VET-9] Follow-up wellness exam and musculoskeletal assessment.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(10,2,2,5,3,'medical','2026-11-11','10:30:00','2026-11-11 10:30:00','2026-11-11 11:05:00','[SAMPLE-VET-10] Routine senior blood screening profile.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(11,2,2,1,3,'medical','2026-11-11','11:00:00','2026-11-11 11:00:00','2026-11-11 11:20:00','[SAMPLE-VET-11] Follow-up vaccine check and booster.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(12,2,2,3,3,'medical','2026-11-12','10:00:00','2026-11-12 10:00:00','2026-11-12 11:00:00','[SAMPLE-VET-12] Complete feline dental examination and tartar cleaning.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(13,2,2,4,3,'medical','2026-11-12','10:45:00','2026-11-12 10:45:00','2026-11-12 11:15:00','[SAMPLE-VET-13] Wellness checkup and nutritional consultation.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(14,2,2,2,3,'medical','2026-11-13','09:30:00','2026-11-13 09:30:00','2026-11-13 10:05:00','[SAMPLE-VET-14] Pre-travel diagnostic blood test panel.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(15,2,2,5,3,'medical','2026-11-13','10:00:00','2026-11-13 10:00:00','2026-11-13 10:20:00','[SAMPLE-VET-15] Canine DHPP and leptospirosis vaccination.','2026-11-13 11:26:40','2026-11-13 11:26:40'),(16,2,2,1,3,'medical','2026-11-13','11:00:00','2026-11-13 11:00:00','2026-11-13 11:30:00','[SAMPLE-VET-16] Quarterly clinical health assessment.','2026-11-13 11:26:40','2026-11-13 11:26:40');
/*!40000 ALTER TABLE `appointment` ENABLE KEYS */;
UNLOCK TABLES;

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
  KEY `pet_id` (`pet_id`),
  CONSTRAINT `appointment_pet_ibfk_1` FOREIGN KEY (`appointment_id`) REFERENCES `appointment` (`appointment_id`),
  CONSTRAINT `appointment_pet_ibfk_2` FOREIGN KEY (`pet_id`) REFERENCES `pet` (`pet_id`)
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `appointment_pet`
--

LOCK TABLES `appointment_pet` WRITE;
/*!40000 ALTER TABLE `appointment_pet` DISABLE KEYS */;
INSERT INTO `appointment_pet` VALUES (1,1,1),(2,2,3),(3,3,4),(4,4,6),(5,5,7),(6,6,2),(7,7,3),(8,8,5),(9,9,1),(10,10,7),(11,11,2),(12,12,4),(13,13,6),(14,14,3),(15,15,7),(16,16,1);
/*!40000 ALTER TABLE `appointment_pet` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `appointment_status`
--

LOCK TABLES `appointment_status` WRITE;
/*!40000 ALTER TABLE `appointment_status` DISABLE KEYS */;
INSERT INTO `appointment_status` VALUES (1,'Pending','Request submitted by customer, awaiting receptionist',1,'2026-11-13 11:26:39'),(2,'Awaiting Customer Response','Receptionist is waiting for the customer',2,'2026-11-13 11:26:39'),(3,'Confirmed','Request accepted by receptionist',3,'2026-11-13 11:26:39'),(4,'Rejected','Request declined',4,'2026-11-13 11:26:39'),(5,'Cancelled','Cancelled',5,'2026-11-13 11:26:39'),(6,'In Progress','Service underway',6,'2026-11-13 11:26:39'),(7,'Completed','Service finished',7,'2026-11-13 11:26:39'),(8,'No-Show','Customer did not attend',8,'2026-11-13 11:26:39');
/*!40000 ALTER TABLE `appointment_status` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `audit_log`
--

LOCK TABLES `audit_log` WRITE;
/*!40000 ALTER TABLE `audit_log` DISABLE KEYS */;
INSERT INTO `audit_log` VALUES (1,13,NULL,'super_admin.provisioned','user_account',13,NULL,'Initial Super Administrator account (superadmin@vetgrpet.local) provisioned via controlled setup.',NULL,NULL,'CLI','2026-11-13 11:26:40'),(2,13,1,'sysadmin.provisioned','user_account',14,NULL,'System Administrator account (sysadmin.petstore@vetgrpet.local) created for Pet Store.',NULL,NULL,'CLI','2026-11-13 11:26:40'),(3,13,2,'sysadmin.provisioned','user_account',15,NULL,'System Administrator account (sysadmin.vetclinic@vetgrpet.local) created for Veterinary Clinic.',NULL,NULL,'CLI','2026-11-13 11:26:40'),(4,13,3,'sysadmin.provisioned','user_account',16,NULL,'System Administrator account (sysadmin.grooming@vetgrpet.local) created for Grooming Services.',NULL,NULL,'CLI','2026-11-13 11:26:40');
/*!40000 ALTER TABLE `audit_log` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `branch`
--

LOCK TABLES `branch` WRITE;
/*!40000 ALTER TABLE `branch` DISABLE KEYS */;
INSERT INTO `branch` VALUES (1,3,'Grooming Services - Main Branch',NULL,NULL,'Sample City',NULL,NULL,'000-000-0000',NULL,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(2,1,'Pet Store - Main Branch',NULL,NULL,'Sample City',NULL,NULL,'000-000-0000',NULL,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(3,2,'Veterinary Clinic - Main Branch',NULL,NULL,'Sample City',NULL,NULL,'000-000-0000',NULL,'active','2026-11-13 11:26:39','2026-11-13 11:26:39');
/*!40000 ALTER TABLE `branch` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=26 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `business_position`
--

LOCK TABLES `business_position` WRITE;
/*!40000 ALTER TABLE `business_position` DISABLE KEYS */;
INSERT INTO `business_position` VALUES (6,2,'Inventory Manager','Oversees medical supplies, pharmaceuticals, receiving, and inventory accuracy','active','2026-11-13 11:26:21','2026-11-13 11:26:21'),(7,3,'Bather','Bathing, brushing, ear cleaning, and nail trimming','active','2026-11-13 11:26:21','2026-11-13 11:26:21'),(8,3,'Inventory Manager','Grooming stock oversight: tracks inventory levels, receiving, and supplies','active','2026-11-13 11:26:21','2026-11-13 11:26:21'),(9,1,'System Administrator','Manages Pet Store accounts, roles, and positions','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(10,1,'Business Manager — Pet Store','Operational manager for Pet Store','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(11,1,'Inventory Manager','Oversees Pet Store stock levels, receiving, and inventory accuracy','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(12,1,'Receptionist','Front-desk customer assistance for Pet Store','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(13,2,'System Administrator','Manages Veterinary Clinic accounts, roles, and positions','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(14,2,'Business Manager — Veterinary Clinic','Operational manager for Veterinary Clinic','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(15,2,'Lead Veterinarian','Senior veterinarian overseeing clinical consultations and records','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(16,2,'Associate Veterinarian','Licensed veterinarian performing exams and treatments','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(17,2,'Veterinary Nurse','Administers prescribed treatments and documents nursing care','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(18,2,'Veterinary Technician','Performs diagnostic and technical clinical procedures','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(19,2,'Receptionist','Clinical front-desk and appointment coordination','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(20,3,'System Administrator','Manages Grooming Services accounts, roles, and positions','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(21,3,'Business Manager — Grooming Services','Operational manager for Grooming Services','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(22,3,'Master Stylist','Advanced styling, breed standard cuts, and specialized grooming','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(23,3,'Receptionist','Grooming appointment intake and scheduling','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(24,3,'Stylist','Pet styling, haircuts, and coat finishing','active','2026-11-13 11:26:39','2026-11-13 11:26:39');
/*!40000 ALTER TABLE `business_position` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `business_product`
--

LOCK TABLES `business_product` WRITE;
/*!40000 ALTER TABLE `business_product` DISABLE KEYS */;
INSERT INTO `business_product` VALUES (1,1,1,13.50,'active',0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(2,3,1,12.50,'active',0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(3,3,2,18.00,'active',0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(4,3,3,9.75,'active',0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(5,3,4,11.00,'active',0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(6,1,5,24.00,'active',0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(7,1,6,5.50,'active',0,'2026-11-13 11:26:39','2026-11-13 11:26:39');
/*!40000 ALTER TABLE `business_product` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `business_settings`
--

DROP TABLE IF EXISTS `business_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_settings` (
  `setting_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `business_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contact_number` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `max_appointment_overlap_minutes` int unsigned NOT NULL DEFAULT '15',
  `cod_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `gcash_mobile` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gcash_verified` tinyint(1) NOT NULL DEFAULT '0',
  `maya_mobile` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `maya_verified` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_id`),
  UNIQUE KEY `business_unit_id` (`business_unit_id`),
  CONSTRAINT `business_settings_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `business_settings`
--

LOCK TABLES `business_settings` WRITE;
/*!40000 ALTER TABLE `business_settings` DISABLE KEYS */;
INSERT INTO `business_settings` VALUES (1,1,'VETGRPET Pet Store','petstore@vetgrpet.local','09175550100',15,1,NULL,0,NULL,0,'2026-11-13 11:26:21','2026-11-13 11:26:21');
/*!40000 ALTER TABLE `business_settings` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `business_unit`
--

LOCK TABLES `business_unit` WRITE;
/*!40000 ALTER TABLE `business_unit` DISABLE KEYS */;
INSERT INTO `business_unit` VALUES (1,'Pet Store','active','2026-11-13 11:26:03','2026-11-13 11:26:03'),(2,'Veterinary Clinic','active','2026-11-13 11:26:03','2026-11-13 11:26:03'),(3,'Grooming Services','active','2026-11-13 11:26:03','2026-11-13 11:26:03');
/*!40000 ALTER TABLE `business_unit` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `cart`
--

LOCK TABLES `cart` WRITE;
/*!40000 ALTER TABLE `cart` DISABLE KEYS */;
/*!40000 ALTER TABLE `cart` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `cart_item`
--

LOCK TABLES `cart_item` WRITE;
/*!40000 ALTER TABLE `cart_item` DISABLE KEYS */;
/*!40000 ALTER TABLE `cart_item` ENABLE KEYS */;
UNLOCK TABLES;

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
  `customer_status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`customer_id`),
  UNIQUE KEY `user_account_id` (`user_account_id`),
  CONSTRAINT `customer_ibfk_1` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer`
--

LOCK TABLES `customer` WRITE;
/*!40000 ALTER TABLE `customer` DISABLE KEYS */;
INSERT INTO `customer` VALUES (1,8,'Oliver',NULL,'Vance','555-0101','123 Pinecrest Ave',NULL,'Sample City','Metro Province','1001','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(2,9,'Sophia',NULL,'Martinez','555-0102','456 Oakwood Blvd',NULL,'Sample City','Metro Province','1002','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(3,10,'Liam',NULL,'Gallagher','555-0103','789 Birch Lane',NULL,'Sample City','Metro Province','1003','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(4,11,'Emma',NULL,'Watson','555-0104','321 Maple St',NULL,'Sample City','Metro Province','1004','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(5,12,'Noah',NULL,'Bennett','555-0105','654 Cedar Way',NULL,'Sample City','Metro Province','1005','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(8,13,'Evelyn',NULL,'Sterling',NULL,NULL,NULL,NULL,NULL,NULL,'active','2026-11-13 11:26:40','2026-11-13 11:26:40'),(9,14,'Adrian',NULL,'Mercer',NULL,NULL,NULL,NULL,NULL,NULL,'active','2026-11-13 11:26:40','2026-11-13 11:26:40'),(10,15,'Beatrice',NULL,'Solis',NULL,NULL,NULL,NULL,NULL,NULL,'active','2026-11-13 11:26:40','2026-11-13 11:26:40'),(11,16,'Caleb',NULL,'Thorne',NULL,NULL,NULL,NULL,NULL,NULL,'active','2026-11-13 11:26:40','2026-11-13 11:26:40'),(12,17,'Enzo',NULL,'Machutes','12312345','123',NULL,'City','Province','1000','active','2026-11-13 14:59:30','2026-11-13 14:59:30');
/*!40000 ALTER TABLE `customer` ENABLE KEYS */;
UNLOCK TABLES;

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
  `order_status` enum('pending','confirmed','processing','ready_for_pickup','out_for_delivery','completed','cancelled','delivery_failed') NOT NULL DEFAULT 'pending',
  `total_amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `delivery_address_line1` varchar(255) DEFAULT NULL,
  `delivery_address_line2` varchar(255) DEFAULT NULL,
  `delivery_city` varchar(100) DEFAULT NULL,
  `delivery_province` varchar(100) DEFAULT NULL,
  `delivery_postal_code` varchar(20) DEFAULT NULL,
  `notes` text,
  `delivery_failure_reason` varchar(255) DEFAULT NULL,
  `delivery_employee_id` int unsigned DEFAULT NULL,
  `delivery_failed_at` datetime DEFAULT NULL,
  `rescheduled_date` date DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`order_id`),
  KEY `customer_id` (`customer_id`),
  KEY `business_unit_id` (`business_unit_id`),
  KEY `branch_id` (`branch_id`),
  KEY `fk_order_deliv_emp` (`delivery_employee_id`),
  CONSTRAINT `customer_order_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`),
  CONSTRAINT `customer_order_ibfk_2` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `customer_order_ibfk_3` FOREIGN KEY (`branch_id`) REFERENCES `branch` (`branch_id`),
  CONSTRAINT `fk_order_deliv_emp` FOREIGN KEY (`delivery_employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer_order`
--

LOCK TABLES `customer_order` WRITE;
/*!40000 ALTER TABLE `customer_order` DISABLE KEYS */;
/*!40000 ALTER TABLE `customer_order` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer_registration_pending`
--

LOCK TABLES `customer_registration_pending` WRITE;
/*!40000 ALTER TABLE `customer_registration_pending` DISABLE KEYS */;
/*!40000 ALTER TABLE `customer_registration_pending` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customer_review`
--

LOCK TABLES `customer_review` WRITE;
/*!40000 ALTER TABLE `customer_review` DISABLE KEYS */;
/*!40000 ALTER TABLE `customer_review` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `email_otp_failure_log`
--

LOCK TABLES `email_otp_failure_log` WRITE;
/*!40000 ALTER TABLE `email_otp_failure_log` DISABLE KEYS */;
/*!40000 ALTER TABLE `email_otp_failure_log` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `email_otp_send_log`
--

LOCK TABLES `email_otp_send_log` WRITE;
/*!40000 ALTER TABLE `email_otp_send_log` DISABLE KEYS */;
INSERT INTO `email_otp_send_log` VALUES (1,'giatay.bogoka@gmail.com','127.0.0.1','2026-11-13 14:48:13'),(2,'gian.machutes6921@gmail.com','127.0.0.1','2026-11-13 14:48:41'),(3,'gian.machutes6921@gmail.com','127.0.0.1','2026-11-13 14:49:57'),(4,'gian.machutes6921@gmail.com','127.0.0.1','2026-11-13 14:57:18');
/*!40000 ALTER TABLE `email_otp_send_log` ENABLE KEYS */;
UNLOCK TABLES;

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
  KEY `fk_employee_business_unit` (`business_unit_id`),
  CONSTRAINT `employee_ibfk_1` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`),
  CONSTRAINT `fk_employee_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `employee`
--

LOCK TABLES `employee` WRITE;
/*!40000 ALTER TABLE `employee` DISABLE KEYS */;
INSERT INTO `employee` VALUES (1,1,3,'Maya','Lin','Inventory Manager','0917-555-0304','active','2026-11-13 11:26:21','2026-11-13 11:26:21'),(2,2,2,'Dr. Elena','Vance','Lead Veterinarian',NULL,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(3,3,3,'Marcus','Chen','Business Manager — Grooming Services',NULL,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(4,4,2,'Claire','Dubois','Business Manager — Veterinary Clinic',NULL,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(5,5,1,'David','Reyes','Business Manager — Pet Store',NULL,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(6,6,2,'Hannah','Kim','Veterinary Nurse',NULL,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(7,7,3,'Owen','Bennett','Master Stylist',NULL,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(9,13,1,'Evelyn','Sterling','Super Administrator',NULL,'active','2026-11-13 11:26:40','2026-11-13 11:26:40'),(10,14,1,'Adrian','Mercer','System Administrator',NULL,'active','2026-11-13 11:26:40','2026-11-13 11:26:40'),(11,15,2,'Beatrice','Solis','System Administrator',NULL,'active','2026-11-13 11:26:40','2026-11-13 11:26:40'),(12,16,3,'Caleb','Thorne','System Administrator',NULL,'active','2026-11-13 11:26:40','2026-11-13 11:26:40');
/*!40000 ALTER TABLE `employee` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `employee_invitation`
--

DROP TABLE IF EXISTS `employee_invitation`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_invitation` (
  `invitation_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_account_id` int unsigned NOT NULL,
  `employee_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `invited_email` varchar(255) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `status` enum('pending','accepted','revoked','expired') NOT NULL DEFAULT 'pending',
  `expires_at` datetime NOT NULL,
  `accepted_at` datetime DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `revoke_reason` varchar(100) DEFAULT NULL,
  `email_submission_status` enum('pending','submitted','failed') NOT NULL DEFAULT 'pending',
  `email_submitted_at` datetime DEFAULT NULL,
  `email_failed_at` datetime DEFAULT NULL,
  `email_error` varchar(255) DEFAULT NULL,
  `created_by_user_id` int unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`invitation_id`),
  UNIQUE KEY `uk_emp_inv_token_hash` (`token_hash`),
  KEY `idx_emp_inv_employee_status` (`employee_id`,`status`),
  KEY `idx_emp_inv_user_status` (`user_account_id`,`status`),
  KEY `idx_emp_inv_unit_status_created` (`business_unit_id`,`status`,`created_at`),
  KEY `idx_emp_inv_status_expires` (`status`,`expires_at`),
  KEY `fk_emp_inv_creator` (`created_by_user_id`),
  CONSTRAINT `fk_emp_inv_business_unit` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`),
  CONSTRAINT `fk_emp_inv_creator` FOREIGN KEY (`created_by_user_id`) REFERENCES `user_account` (`user_account_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_emp_inv_employee` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`),
  CONSTRAINT `fk_emp_inv_user` FOREIGN KEY (`user_account_id`) REFERENCES `user_account` (`user_account_id`),
  CONSTRAINT `chk_emp_inv_email_ts` CHECK ((((`email_submission_status` <> _cp850'submitted') or (`email_submitted_at` is not null)) and ((`email_submission_status` <> _cp850'failed') or (`email_failed_at` is not null)))),
  CONSTRAINT `chk_emp_inv_expiry_window` CHECK ((`expires_at` > `created_at`)),
  CONSTRAINT `chk_emp_inv_mutually_exclusive` CHECK (((`accepted_at` is null) or (`revoked_at` is null))),
  CONSTRAINT `chk_emp_inv_terminal_ts` CHECK ((((`status` <> _cp850'accepted') or (`accepted_at` is not null)) and ((`status` <> _cp850'revoked') or (`revoked_at` is not null)))),
  CONSTRAINT `chk_emp_inv_token_hash_len` CHECK ((char_length(`token_hash`) = 64))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `employee_invitation`
--

LOCK TABLES `employee_invitation` WRITE;
/*!40000 ALTER TABLE `employee_invitation` DISABLE KEYS */;
/*!40000 ALTER TABLE `employee_invitation` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `employee_work_status`
--

DROP TABLE IF EXISTS `employee_work_status`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_work_status` (
  `status_id` int unsigned NOT NULL AUTO_INCREMENT,
  `employee_id` int unsigned NOT NULL,
  `work_status` enum('On Duty','Free','Not Present') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Free',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`status_id`),
  UNIQUE KEY `employee_id` (`employee_id`),
  CONSTRAINT `employee_work_status_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `employee_work_status`
--

LOCK TABLES `employee_work_status` WRITE;
/*!40000 ALTER TABLE `employee_work_status` DISABLE KEYS */;
/*!40000 ALTER TABLE `employee_work_status` ENABLE KEYS */;
UNLOCK TABLES;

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
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`inventory_id`),
  UNIQUE KEY `business_product_id` (`business_product_id`),
  CONSTRAINT `inventory_ibfk_1` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `inventory`
--

LOCK TABLES `inventory` WRITE;
/*!40000 ALTER TABLE `inventory` DISABLE KEYS */;
INSERT INTO `inventory` VALUES (1,2,40,0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(2,3,15,0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(3,4,3,0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(4,5,0,0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(5,1,25,0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(6,6,30,0,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(7,7,50,0,'2026-11-13 11:26:39','2026-11-13 11:26:39');
/*!40000 ALTER TABLE `inventory` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `inventory_access_key`
--

DROP TABLE IF EXISTS `inventory_access_key`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_access_key` (
  `key_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `key_code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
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
-- Dumping data for table `inventory_access_key`
--

LOCK TABLES `inventory_access_key` WRITE;
/*!40000 ALTER TABLE `inventory_access_key` DISABLE KEYS */;
/*!40000 ALTER TABLE `inventory_access_key` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `inventory_batch`
--

LOCK TABLES `inventory_batch` WRITE;
/*!40000 ALTER TABLE `inventory_batch` DISABLE KEYS */;
/*!40000 ALTER TABLE `inventory_batch` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `inventory_movement`
--

LOCK TABLES `inventory_movement` WRITE;
/*!40000 ALTER TABLE `inventory_movement` DISABLE KEYS */;
/*!40000 ALTER TABLE `inventory_movement` ENABLE KEYS */;
UNLOCK TABLES;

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
  `reservation_status` enum('active','fulfilled','cancelled') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`reservation_id`),
  KEY `order_item_id` (`order_item_id`),
  KEY `inventory_id` (`inventory_id`),
  KEY `batch_id` (`batch_id`),
  CONSTRAINT `inventory_reservation_ibfk_1` FOREIGN KEY (`order_item_id`) REFERENCES `order_item` (`order_item_id`),
  CONSTRAINT `inventory_reservation_ibfk_2` FOREIGN KEY (`inventory_id`) REFERENCES `inventory` (`inventory_id`),
  CONSTRAINT `inventory_reservation_ibfk_3` FOREIGN KEY (`batch_id`) REFERENCES `inventory_batch` (`batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `inventory_reservation`
--

LOCK TABLES `inventory_reservation` WRITE;
/*!40000 ALTER TABLE `inventory_reservation` DISABLE KEYS */;
/*!40000 ALTER TABLE `inventory_reservation` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `invoice_item`
--

DROP TABLE IF EXISTS `invoice_item`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_item` (
  `invoice_item_id` int unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int unsigned NOT NULL,
  `performed_service_id` int unsigned NOT NULL,
  `unit_price` decimal(10,2) NOT NULL,
  `quantity` int NOT NULL DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`invoice_item_id`),
  KEY `invoice_id` (`invoice_id`),
  KEY `performed_service_id` (`performed_service_id`),
  CONSTRAINT `invoice_item_ibfk_1` FOREIGN KEY (`invoice_id`) REFERENCES `service_invoice` (`invoice_id`),
  CONSTRAINT `invoice_item_ibfk_2` FOREIGN KEY (`performed_service_id`) REFERENCES `performed_service` (`performed_service_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `invoice_item`
--

LOCK TABLES `invoice_item` WRITE;
/*!40000 ALTER TABLE `invoice_item` DISABLE KEYS */;
/*!40000 ALTER TABLE `invoice_item` ENABLE KEYS */;
UNLOCK TABLES;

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
  `day_name` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_open` tinyint(1) NOT NULL DEFAULT '1',
  `open_time` time DEFAULT '08:00:00',
  `close_time` time DEFAULT '19:00:00',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`hours_id`),
  UNIQUE KEY `uq_unit_day` (`business_unit_id`,`day_of_week`),
  CONSTRAINT `operating_hours_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `operating_hours`
--

LOCK TABLES `operating_hours` WRITE;
/*!40000 ALTER TABLE `operating_hours` DISABLE KEYS */;
INSERT INTO `operating_hours` VALUES (1,1,1,'Monday',1,'08:00:00','19:00:00','2026-11-13 11:26:21','2026-11-13 11:26:21'),(2,1,2,'Tuesday',1,'08:00:00','19:00:00','2026-11-13 11:26:21','2026-11-13 11:26:21'),(3,1,3,'Wednesday',1,'08:00:00','19:00:00','2026-11-13 11:26:21','2026-11-13 11:26:21'),(4,1,4,'Thursday',1,'08:00:00','19:00:00','2026-11-13 11:26:21','2026-11-13 11:26:21'),(5,1,5,'Friday',1,'08:00:00','19:00:00','2026-11-13 11:26:21','2026-11-13 11:26:21'),(6,1,6,'Saturday',1,'09:00:00','18:00:00','2026-11-13 11:26:21','2026-11-13 11:26:21'),(7,1,7,'Sunday',1,'09:00:00','17:00:00','2026-11-13 11:26:21','2026-11-13 11:26:21');
/*!40000 ALTER TABLE `operating_hours` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `order_item`
--

LOCK TABLES `order_item` WRITE;
/*!40000 ALTER TABLE `order_item` DISABLE KEYS */;
/*!40000 ALTER TABLE `order_item` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `otp_verification`
--

DROP TABLE IF EXISTS `otp_verification`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `otp_verification` (
  `otp_id` int unsigned NOT NULL AUTO_INCREMENT,
  `business_unit_id` int unsigned NOT NULL,
  `service_type` enum('gcash','maya') COLLATE utf8mb4_unicode_ci NOT NULL,
  `mobile_number` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `otp_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` datetime NOT NULL,
  `is_verified` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`otp_id`),
  KEY `business_unit_id` (`business_unit_id`),
  CONSTRAINT `otp_verification_ibfk_1` FOREIGN KEY (`business_unit_id`) REFERENCES `business_unit` (`business_unit_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `otp_verification`
--

LOCK TABLES `otp_verification` WRITE;
/*!40000 ALTER TABLE `otp_verification` DISABLE KEYS */;
/*!40000 ALTER TABLE `otp_verification` ENABLE KEYS */;
UNLOCK TABLES;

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
  `original_payment_id` int unsigned DEFAULT NULL,
  `payment_type` enum('payment','refund') NOT NULL DEFAULT 'payment',
  `amount` decimal(12,2) NOT NULL,
  `payment_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `payment_method` varchar(50) NOT NULL DEFAULT 'cash',
  `payment_status` enum('pending','completed','failed','refunded') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`payment_id`),
  KEY `invoice_id` (`invoice_id`),
  KEY `sale_id` (`sale_id`),
  KEY `order_id` (`order_id`),
  KEY `original_payment_id` (`original_payment_id`),
  CONSTRAINT `payment_ibfk_1` FOREIGN KEY (`invoice_id`) REFERENCES `service_invoice` (`invoice_id`),
  CONSTRAINT `payment_ibfk_2` FOREIGN KEY (`sale_id`) REFERENCES `sale` (`sale_id`),
  CONSTRAINT `payment_ibfk_3` FOREIGN KEY (`order_id`) REFERENCES `customer_order` (`order_id`),
  CONSTRAINT `payment_ibfk_4` FOREIGN KEY (`original_payment_id`) REFERENCES `payment` (`payment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `payment`
--

LOCK TABLES `payment` WRITE;
/*!40000 ALTER TABLE `payment` DISABLE KEYS */;
/*!40000 ALTER TABLE `payment` ENABLE KEYS */;
UNLOCK TABLES;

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
  `performed_status` enum('pending','completed','cancelled') NOT NULL DEFAULT 'pending',
  `performer_employee_id` int unsigned DEFAULT NULL,
  `notes` text,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`performed_service_id`),
  KEY `requested_pet_service_id` (`requested_pet_service_id`),
  KEY `appointment_pet_id` (`appointment_pet_id`),
  KEY `service_id` (`service_id`),
  KEY `performer_employee_id` (`performer_employee_id`),
  CONSTRAINT `performed_service_ibfk_1` FOREIGN KEY (`requested_pet_service_id`) REFERENCES `requested_pet_service` (`requested_pet_service_id`),
  CONSTRAINT `performed_service_ibfk_2` FOREIGN KEY (`appointment_pet_id`) REFERENCES `appointment_pet` (`appointment_pet_id`),
  CONSTRAINT `performed_service_ibfk_3` FOREIGN KEY (`service_id`) REFERENCES `service` (`service_id`),
  CONSTRAINT `performed_service_ibfk_4` FOREIGN KEY (`performer_employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `performed_service`
--

LOCK TABLES `performed_service` WRITE;
/*!40000 ALTER TABLE `performed_service` DISABLE KEYS */;
INSERT INTO `performed_service` VALUES (1,1,1,8,48.00,1,'completed',2,'Clinical service for appointment #1','2026-11-13 11:26:40','2026-11-13 11:26:40'),(2,2,2,11,140.00,1,'completed',2,'Clinical service for appointment #2','2026-11-13 11:26:40','2026-11-13 11:26:40'),(3,3,3,9,38.00,1,'completed',6,'Clinical service for appointment #3','2026-11-13 11:26:40','2026-11-13 11:26:40'),(4,4,4,8,48.00,1,'completed',2,'Clinical service for appointment #4','2026-11-13 11:26:40','2026-11-13 11:26:40'),(5,5,5,10,85.00,1,'completed',2,'Clinical service for appointment #5','2026-11-13 11:26:40','2026-11-13 11:26:40'),(6,6,6,9,38.00,1,'pending',6,'Clinical service for appointment #6','2026-11-13 11:26:40','2026-11-13 11:26:40'),(7,7,7,11,140.00,1,'pending',2,'Clinical service for appointment #7','2026-11-13 11:26:40','2026-11-13 11:26:40'),(8,8,8,12,32.00,1,'pending',6,'Clinical service for appointment #8','2026-11-13 11:26:40','2026-11-13 11:26:40'),(9,9,9,8,48.00,1,'pending',2,'Clinical service for appointment #9','2026-11-13 11:26:40','2026-11-13 11:26:40'),(10,10,10,10,85.00,1,'pending',2,'Clinical service for appointment #10','2026-11-13 11:26:40','2026-11-13 11:26:40'),(11,11,11,9,38.00,1,'pending',6,'Clinical service for appointment #11','2026-11-13 11:26:40','2026-11-13 11:26:40'),(12,12,12,11,140.00,1,'pending',2,'Clinical service for appointment #12','2026-11-13 11:26:40','2026-11-13 11:26:40'),(13,13,13,8,48.00,1,'pending',2,'Clinical service for appointment #13','2026-11-13 11:26:40','2026-11-13 11:26:40'),(14,14,14,10,85.00,1,'pending',2,'Clinical service for appointment #14','2026-11-13 11:26:40','2026-11-13 11:26:40'),(15,15,15,9,38.00,1,'pending',6,'Clinical service for appointment #15','2026-11-13 11:26:40','2026-11-13 11:26:40'),(16,16,16,8,48.00,1,'pending',2,'Clinical service for appointment #16','2026-11-13 11:26:40','2026-11-13 11:26:40');
/*!40000 ALTER TABLE `performed_service` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `permission`
--

LOCK TABLES `permission` WRITE;
/*!40000 ALTER TABLE `permission` DISABLE KEYS */;
INSERT INTO `permission` VALUES (1,'appointment.view','View appointment requests of the assigned business unit','2026-11-13 11:26:39'),(2,'appointment.process','Move appointment requests through receptionist-allowed statuses','2026-11-13 11:26:39'),(3,'admin.employees.view','View employees within the assigned business unit','2026-11-13 11:26:39'),(4,'admin.employees.manage','Create and manage employee accounts within the assigned business unit','2026-11-13 11:26:39'),(5,'admin.roles.manage','Manage employee role and permission assignments within the assigned business unit','2026-11-13 11:26:39'),(6,'admin.positions.manage','Manage job positions within the assigned business unit','2026-11-13 11:26:39'),(7,'admin.sysadmin.grant','Grant System Administrator access within the assigned business unit','2026-11-13 11:26:39'),(8,'manager.operations.view','View operational metrics, inventory, and orders within the assigned business unit','2026-11-13 11:26:39'),(9,'clinical.records.view','View clinical consultation and medical records','2026-11-13 11:26:39'),(10,'clinical.records.manage','Create and finalize clinical medical records','2026-11-13 11:26:39'),(11,'inventory.view','View stock levels of the assigned business unit','2026-11-13 11:26:39'),(12,'inventory.manage','Record stock receiving and adjustments in the assigned business unit','2026-11-13 11:26:39'),(13,'delivery.view','View customer delivery orders of the assigned business unit','2026-11-13 11:26:39'),(14,'delivery.update','Update delivery progress of customer orders in the assigned business unit','2026-11-13 11:26:39');
/*!40000 ALTER TABLE `permission` ENABLE KEYS */;
UNLOCK TABLES;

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
  `notes` text,
  `pet_status` enum('active','inactive','deceased') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`pet_id`),
  KEY `customer_id` (`customer_id`),
  CONSTRAINT `pet_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`customer_id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `pet`
--

LOCK TABLES `pet` WRITE;
/*!40000 ALTER TABLE `pet` DISABLE KEYS */;
INSERT INTO `pet` VALUES (1,1,'Barnaby','Dog','Golden Retriever','male','2021-04-12',28.50,'Golden cream','[SAMPLE] Friendly retriever.','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(2,1,'Whiskers','Cat','Domestic Shorthair','female','2023-01-10',4.20,'Calico','[SAMPLE] Quiet and curious.','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(3,2,'Bella','Dog','French Bulldog','female','2022-08-19',11.00,'Brindle','[SAMPLE] Playful frenchie.','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(4,3,'Milo','Cat','Maine Coon','male','2020-11-05',7.80,'Tabby grey','[SAMPLE] Large gentle giant.','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(5,3,'Pip','Bird','Canary','unknown','2023-05-14',0.05,'Yellow feathering','[SAMPLE] Healthy canary.','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(6,4,'Daisy','Rabbit','Holland Lop','female','2022-03-22',1.80,'White & brown patches','[SAMPLE] Sweet pet rabbit.','active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(7,5,'Rocky','Dog','German Shepherd','male','2021-09-30',34.00,'Black & tan','[SAMPLE] Active working dog.','active','2026-11-13 11:26:39','2026-11-13 11:26:39');
/*!40000 ALTER TABLE `pet` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product`
--

LOCK TABLES `product` WRITE;
/*!40000 ALTER TABLE `product` DISABLE KEYS */;
INSERT INTO `product` VALUES (1,'Oatmeal Pet Shampoo 250ml','[SAMPLE] Gentle oatmeal shampoo for sensitive skin.','Grooming Supplies',NULL,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(2,'Deshedding Brush','[SAMPLE] Reduces shedding for dogs and cats.','Grooming Supplies',NULL,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(3,'Nail Clippers','[SAMPLE] Stainless steel clippers with safety guard.','Grooming Supplies',NULL,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(4,'Leave-in Conditioner Spray','[SAMPLE] Detangling spray (seeded out of stock for testing).','Grooming Supplies',NULL,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(5,'Adult Dog Kibble 2kg','[SAMPLE] Dry food for adult dogs.','Food',NULL,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(6,'Cat Feather Toy','[SAMPLE] Interactive wand toy.','Toys',NULL,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39');
/*!40000 ALTER TABLE `product` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `purchase_order`
--

DROP TABLE IF EXISTS `purchase_order`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_order` (
  `purchase_order_id` int unsigned NOT NULL AUTO_INCREMENT,
  `po_number` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `supplier_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contact_person` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `supplier_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `supplier_phone` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `order_date` datetime NOT NULL,
  `po_status` enum('Draft','Ordered','Partially Received','Fully Received','Cancelled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Ordered',
  `created_by_employee_id` int unsigned NOT NULL,
  `total_cost` decimal(12,2) NOT NULL DEFAULT '0.00',
  `notes` text COLLATE utf8mb4_unicode_ci,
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
-- Dumping data for table `purchase_order`
--

LOCK TABLES `purchase_order` WRITE;
/*!40000 ALTER TABLE `purchase_order` DISABLE KEYS */;
/*!40000 ALTER TABLE `purchase_order` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `purchase_order_item`
--

LOCK TABLES `purchase_order_item` WRITE;
/*!40000 ALTER TABLE `purchase_order_item` DISABLE KEYS */;
/*!40000 ALTER TABLE `purchase_order_item` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `purchase_order_request`
--

DROP TABLE IF EXISTS `purchase_order_request`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_order_request` (
  `request_id` int unsigned NOT NULL AUTO_INCREMENT,
  `request_number` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `requested_by_employee_id` int unsigned NOT NULL,
  `request_date` datetime NOT NULL,
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `priority` enum('Low','Medium','High','Urgent') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Medium',
  `needed_by_date` date DEFAULT NULL,
  `notes` text COLLATE utf8mb4_unicode_ci,
  `request_status` enum('Pending','Approved','Rejected','Fulfilled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Pending',
  `reviewed_by_employee_id` int unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_notes` text COLLATE utf8mb4_unicode_ci,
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
-- Dumping data for table `purchase_order_request`
--

LOCK TABLES `purchase_order_request` WRITE;
/*!40000 ALTER TABLE `purchase_order_request` DISABLE KEYS */;
/*!40000 ALTER TABLE `purchase_order_request` ENABLE KEYS */;
UNLOCK TABLES;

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
  `notes` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`request_item_id`),
  KEY `request_id` (`request_id`),
  KEY `business_product_id` (`business_product_id`),
  CONSTRAINT `purchase_order_request_item_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `purchase_order_request` (`request_id`) ON DELETE CASCADE,
  CONSTRAINT `purchase_order_request_item_ibfk_2` FOREIGN KEY (`business_product_id`) REFERENCES `business_product` (`business_product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `purchase_order_request_item`
--

LOCK TABLES `purchase_order_request_item` WRITE;
/*!40000 ALTER TABLE `purchase_order_request_item` DISABLE KEYS */;
/*!40000 ALTER TABLE `purchase_order_request_item` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `refund_request`
--

DROP TABLE IF EXISTS `refund_request`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `refund_request` (
  `refund_request_id` int unsigned NOT NULL AUTO_INCREMENT,
  `refund_reference` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `customer_id` int unsigned NOT NULL,
  `order_id` int unsigned DEFAULT NULL,
  `sale_id` int unsigned DEFAULT NULL,
  `payment_id` int unsigned DEFAULT NULL,
  `channel` enum('online','walkin') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'online',
  `requested_amount` decimal(12,2) NOT NULL,
  `approved_amount` decimal(12,2) DEFAULT NULL,
  `customer_reason` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `supporting_evidence` text COLLATE utf8mb4_unicode_ci,
  `request_status` enum('pending','approved','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `decided_by_employee_id` int unsigned DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `rejection_reason` text COLLATE utf8mb4_unicode_ci,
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
  CONSTRAINT `refund_request_ibfk_6` FOREIGN KEY (`decided_by_employee_id`) REFERENCES `employee` (`employee_id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `refund_request`
--

LOCK TABLES `refund_request` WRITE;
/*!40000 ALTER TABLE `refund_request` DISABLE KEYS */;
/*!40000 ALTER TABLE `refund_request` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `requested_pet_service`
--

LOCK TABLES `requested_pet_service` WRITE;
/*!40000 ALTER TABLE `requested_pet_service` DISABLE KEYS */;
INSERT INTO `requested_pet_service` VALUES (1,1,8,48.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(2,2,11,140.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(3,3,9,38.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(4,4,8,48.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(5,5,10,85.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(6,6,9,38.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(7,7,11,140.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(8,8,12,32.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(9,9,8,48.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(10,10,10,85.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(11,11,9,38.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(12,12,11,140.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(13,13,8,48.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(14,14,10,85.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(15,15,9,38.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40'),(16,16,8,48.00,'approved','2026-11-13 11:26:40','2026-11-13 11:26:40');
/*!40000 ALTER TABLE `requested_pet_service` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `role`
--

LOCK TABLES `role` WRITE;
/*!40000 ALTER TABLE `role` DISABLE KEYS */;
INSERT INTO `role` VALUES (1,'VETERINARIAN_WORKSPACE','Veterinarian Workspace — for employees assigned veterinarian access.','2026-11-13 11:20:49'),(2,'VETERINARY_NURSE_WORKSPACE','Veterinary Nurse Workspace — for employees assigned veterinary nurse access.','2026-11-13 11:20:49'),(3,'VETERINARY_TECHNICIAN_WORKSPACE','Veterinary Technician Workspace — for employees assigned veterinary technician access.','2026-11-13 11:20:49'),(4,'STYLIST_WORKSPACE','Stylist Workspace — for employees assigned pet stylist access.','2026-11-13 11:26:21'),(5,'BATHER_WORKSPACE','Bather Workspace — for employees assigned pet bather access.','2026-11-13 11:26:21'),(6,'SUPER_ADMINISTRATOR','Highest-level permanent account with unrestricted system-wide administrative access','2026-11-13 11:26:39'),(7,'SYSTEM_ADMINISTRATOR','Manages accounts, roles, positions, and permissions within the assigned business unit','2026-11-13 11:26:39'),(8,'BUSINESS_MANAGER','Operational management within the assigned business unit','2026-11-13 11:26:39'),(9,'RECEPTIONIST','Customer-facing administration and appointment coordination','2026-11-13 11:26:39'),(10,'VETERINARIAN','Consultation, diagnosis, treatment and medical records','2026-11-13 11:26:39'),(11,'NURSE','Administers authorized treatments and documents nursing work','2026-11-13 11:26:39'),(12,'TECHNICIAN','Technical tasks and diagnostic processing','2026-11-13 11:26:39'),(13,'INVENTORY_MANAGER','Pet Store stock oversight: tracks inventory levels, receiving, and stock accuracy','2026-11-13 11:26:39'),(14,'DELIVERY_PERSONNEL','Pet Store order delivery: views assigned delivery orders and updates delivery progress','2026-11-13 11:26:39');
/*!40000 ALTER TABLE `role` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `role_permission`
--

LOCK TABLES `role_permission` WRITE;
/*!40000 ALTER TABLE `role_permission` DISABLE KEYS */;
INSERT INTO `role_permission` VALUES (1,1),(2,1),(3,1),(6,1),(7,1),(8,1),(9,1),(10,1),(11,1),(12,1),(6,2),(9,2),(6,3),(7,3),(6,4),(7,4),(6,5),(7,5),(6,6),(7,6),(6,7),(7,7),(6,8),(8,8),(1,9),(2,9),(6,9),(8,9),(10,9),(11,9),(1,10),(6,10),(10,10),(6,11),(13,11),(6,12),(13,12),(6,13),(14,13),(6,14),(14,14);
/*!40000 ALTER TABLE `role_permission` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sale`
--

LOCK TABLES `sale` WRITE;
/*!40000 ALTER TABLE `sale` DISABLE KEYS */;
/*!40000 ALTER TABLE `sale` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sale_item`
--

LOCK TABLES `sale_item` WRITE;
/*!40000 ALTER TABLE `sale_item` DISABLE KEYS */;
/*!40000 ALTER TABLE `sale_item` ENABLE KEYS */;
UNLOCK TABLES;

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
-- Dumping data for table `schema_migrations`
--

LOCK TABLES `schema_migrations` WRITE;
/*!40000 ALTER TABLE `schema_migrations` DISABLE KEYS */;
INSERT INTO `schema_migrations` VALUES ('001_initial_schema.sql','2026-11-13 11:20:49'),('002_add_customer_middle_name.sql','2026-11-13 11:20:49'),('003_create_customer_reviews.sql','2026-11-13 11:20:49'),('004_super_and_sysadmin_rbac.sql','2026-11-13 11:20:49'),('005_audit_activity_and_petstore_positions.sql','2026-11-13 11:20:49'),('006_veterinary_clinic_system_roles.sql','2026-11-13 11:20:49'),('007_veterinary_clinic_positions_and_roles.sql','2026-11-13 11:20:49'),('008_vetclinic_common_and_clinical_positions.sql','2026-11-13 11:26:21'),('009_rename_senior_veterinary_nurse.sql','2026-11-13 11:26:21'),('010_grooming_services_positions_and_roles.sql','2026-11-13 11:26:21'),('011_petstore_business_manager_schema.sql','2026-11-13 11:26:21'),('012_refund_request_schema.sql','2026-11-13 11:26:21'),('013_grooming_services_catalog_schema.sql','2026-11-13 11:26:21'),('014_inventory_access_keys.sql','2026-11-13 11:26:21'),('015_add_inventory_access_key_revocation.sql','2026-11-13 11:26:21'),('016_petstore_inventory_manager.sql','2026-11-13 11:26:21'),('017_grooming_inventory_manager.sql','2026-11-13 11:26:21'),('018_add_max_appointment_overlap_to_business_settings.sql','2026-11-13 11:26:21'),('019_create_customer_registration_pending.sql','2026-11-13 11:26:21');
/*!40000 ALTER TABLE `schema_migrations` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `service`
--

LOCK TABLES `service` WRITE;
/*!40000 ALTER TABLE `service` DISABLE KEYS */;
INSERT INTO `service` VALUES (1,'Basic Bath & Dry','grooming',NULL,'[SAMPLE] Warm oatmeal shampoo bath, conditioning rinse, towel dry, and gentle blow dry.',25.00,45,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(2,'Full Grooming (Bath + Haircut)','grooming',NULL,'[SAMPLE] Complete bath, fluff dry, breed-standard or custom scissoring, ear care, and sanitary trim.',55.00,90,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(3,'Nail Trim','grooming',NULL,'[SAMPLE] Precision nail clipping and smooth paw-pad filing for comfortable walking.',8.00,15,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(4,'Teeth Brushing','grooming',NULL,'[SAMPLE] Gentle enzymatic tooth cleaning and breath-freshening gum care.',10.00,15,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(5,'De-shedding Treatment','grooming',NULL,'[SAMPLE] Deep undercoat release bath and specialized carding brush-out.',30.00,40,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(8,'Comprehensive Wellness Exam','medical',NULL,'[SAMPLE] Full nose-to-tail physical assessment, weight and vitals check, and preventive care consultation.',48.00,30,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(9,'Core Vaccination Visit','medical',NULL,'[SAMPLE] Administration of age-appropriate core vaccines following a veterinary physical check.',38.00,20,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(10,'Diagnostic Blood & Wellness Panel','medical',NULL,'[SAMPLE] Complete blood count (CBC) and organ chemistry profile for early health screening.',85.00,35,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(11,'Veterinary Dental Assessment & Scaling','medical',NULL,'[SAMPLE] Ultrasonic dental scaling, polishing, and oral health charting under clinical supervision.',140.00,60,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39'),(12,'Microchip Identification Implant','medical',NULL,'[SAMPLE] ISO-standard permanent microchip placement and registry verification.',32.00,15,0.00,0.00,'active','2026-11-13 11:26:39','2026-11-13 11:26:39');
/*!40000 ALTER TABLE `service` ENABLE KEYS */;
UNLOCK TABLES;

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
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`invoice_id`),
  UNIQUE KEY `appointment_id` (`appointment_id`),
  CONSTRAINT `service_invoice_ibfk_1` FOREIGN KEY (`appointment_id`) REFERENCES `appointment` (`appointment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `service_invoice`
--

LOCK TABLES `service_invoice` WRITE;
/*!40000 ALTER TABLE `service_invoice` DISABLE KEYS */;
/*!40000 ALTER TABLE `service_invoice` ENABLE KEYS */;
UNLOCK TABLES;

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
  `adjustment_type` enum('increase','decrease') COLLATE utf8mb4_unicode_ci NOT NULL,
  `quantity_change` int NOT NULL,
  `previous_on_hand` int NOT NULL,
  `new_on_hand` int NOT NULL,
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `related_reference` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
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
-- Dumping data for table `stock_adjustment`
--

LOCK TABLES `stock_adjustment` WRITE;
/*!40000 ALTER TABLE `stock_adjustment` DISABLE KEYS */;
/*!40000 ALTER TABLE `stock_adjustment` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `stock_receiving`
--

DROP TABLE IF EXISTS `stock_receiving`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_receiving` (
  `receiving_id` int unsigned NOT NULL AUTO_INCREMENT,
  `receiving_reference` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `purchase_order_id` int unsigned NOT NULL,
  `business_unit_id` int unsigned NOT NULL,
  `employee_id` int unsigned NOT NULL,
  `receiving_date` datetime NOT NULL,
  `notes` text COLLATE utf8mb4_unicode_ci,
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
-- Dumping data for table `stock_receiving`
--

LOCK TABLES `stock_receiving` WRITE;
/*!40000 ALTER TABLE `stock_receiving` DISABLE KEYS */;
/*!40000 ALTER TABLE `stock_receiving` ENABLE KEYS */;
UNLOCK TABLES;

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
  `rejection_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `notes` text COLLATE utf8mb4_unicode_ci,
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
-- Dumping data for table `stock_receiving_item`
--

LOCK TABLES `stock_receiving_item` WRITE;
/*!40000 ALTER TABLE `stock_receiving_item` DISABLE KEYS */;
/*!40000 ALTER TABLE `stock_receiving_item` ENABLE KEYS */;
UNLOCK TABLES;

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
) ENGINE=InnoDB AUTO_INCREMENT=18 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `user_account`
--

LOCK TABLES `user_account` WRITE;
/*!40000 ALTER TABLE `user_account` DISABLE KEYS */;
INSERT INTO `user_account` VALUES (1,'maya.lin@staff.sample.vetgrpet',NULL,'$2y$10$GQHImahPTzoVsbLPYk8YL.u.QjdW.b6DfZEZJ7hmosTxj75GWWrwe','active',0,NULL,'2026-11-13 11:26:21','2026-11-13 11:26:21'),(2,'elena.vance@staff.sample.vetgrpet',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','inactive',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(3,'marcus.chen@staff.sample.vetgrpet',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','inactive',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(4,'claire.dubois@staff.sample.vetgrpet',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','inactive',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(5,'david.reyes@staff.sample.vetgrpet',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','inactive',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(6,'hannah.kim@staff.sample.vetgrpet',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','inactive',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(7,'owen.bennett@staff.sample.vetgrpet',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','inactive',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(8,'oliver.vance.sample@vetgrpet.local',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','active',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(9,'sophia.martinez.sample@vetgrpet.local',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','active',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(10,'liam.gallagher.sample@vetgrpet.local',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','active',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(11,'emma.watson.sample@vetgrpet.local',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','active',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(12,'noah.bennett.sample@vetgrpet.local',NULL,'$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234','active',0,NULL,'2026-11-13 11:26:39','2026-11-13 11:26:39'),(13,'superadmin@vetgrpet.local','superadmin','$2y$10$Uxv6Ra0jcrH/tq3p7ZBTh.AUDP4fBnr6Fn937iqDhNcbulJCh3n8O','active',1,'2026-11-13 11:26:40','2026-11-13 11:26:40','2026-11-13 11:26:40'),(14,'sysadmin.petstore@vetgrpet.local','sysadmin_petstore','$2y$10$WTiE11GPKqh.gofIFh9h0egGYXkwxHFbqAu9CFqRLeUDNlrJi7mGO','active',0,'2026-11-13 11:26:40','2026-11-13 11:26:40','2026-11-13 11:26:40'),(15,'sysadmin.vetclinic@vetgrpet.local','sysadmin_vetclinic','$2y$10$CJ57U1Ef7hCIyyaVQv5HO.cgXT3xuIUVNAJFWLNdKs9Ly1Bqwiv9q','active',0,'2026-11-13 11:26:40','2026-11-13 11:26:40','2026-11-13 11:26:40'),(16,'sysadmin.grooming@vetgrpet.local','sysadmin_grooming','$2y$10$mAmg23kOkRze.V4LeGOxD.KRCkFrgZomIjWfrWIYw.x3Vjdu9V0C6','active',0,'2026-11-13 11:26:40','2026-11-13 11:26:40','2026-11-13 11:26:40'),(17,'gian.machutes6921@gmail.com',NULL,'$2y$10$MwF8jrIFN3yUAymox9ruO.A.UrhnIr8FBtweugNTpNTWqzBxs2Guu','active',0,'2026-11-13 14:57:37','2026-11-13 14:59:30','2026-11-13 14:59:30');
/*!40000 ALTER TABLE `user_account` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Dumping routines for database 'vetgrpet_db'
--
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-16  1:39:04
