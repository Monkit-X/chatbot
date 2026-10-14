-- MySQL dump 10.13  Distrib 8.0.46, for Linux (x86_64)
--
-- Host: localhost    Database: chatbot
-- ------------------------------------------------------
-- Server version	8.0.46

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
-- Table structure for table `admin_bots`
--

DROP TABLE IF EXISTS `admin_bots`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `admin_bots` (
  `admin_id` bigint unsigned NOT NULL,
  `bot_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`admin_id`,`bot_id`),
  KEY `idx_admin_bots_bot_id` (`bot_id`),
  CONSTRAINT `admin_bots_ibfk_1` FOREIGN KEY (`admin_id`) REFERENCES `admins` (`id`) ON DELETE CASCADE,
  CONSTRAINT `admin_bots_ibfk_2` FOREIGN KEY (`bot_id`) REFERENCES `bots` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `admin_bots`
--

LOCK TABLES `admin_bots` WRITE;
/*!40000 ALTER TABLE `admin_bots` DISABLE KEYS */;
INSERT INTO `admin_bots` VALUES (1,1,'2026-09-24 05:19:55');
/*!40000 ALTER TABLE `admin_bots` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `admins`
--

DROP TABLE IF EXISTS `admins`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `admins` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `admins`
--

LOCK TABLES `admins` WRITE;
/*!40000 ALTER TABLE `admins` DISABLE KEYS */;
INSERT INTO `admins` VALUES (1,'Super admin','taruun93@gmail.com','$2y$10$L3xHCERBetP/AruLnllVHuJfdBA6IKUwYSGVG.CiD5FOxhQcp0Bl6','active','2026-09-24 05:12:06','2026-09-24 05:24:29');
/*!40000 ALTER TABLE `admins` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `api_keys`
--

DROP TABLE IF EXISTS `api_keys`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `api_keys` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `bot_id` bigint unsigned NOT NULL,
  `public_key` varchar(255) NOT NULL,
  `status` enum('active','inactive') DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `public_key` (`public_key`),
  KEY `bot_id` (`bot_id`),
  CONSTRAINT `api_keys_ibfk_1` FOREIGN KEY (`bot_id`) REFERENCES `bots` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `api_keys`
--

LOCK TABLES `api_keys` WRITE;
/*!40000 ALTER TABLE `api_keys` DISABLE KEYS */;
INSERT INTO `api_keys` VALUES (1,1,'pk_live_local_monkitx_2026','inactive','2026-09-24 05:20:29'),(2,10,'pk_live_a4bd7ce7895a7a1c2138d5e002dbf520572099ab38e64e11','active','2026-10-09 06:55:40'),(3,1,'pk_live_e29b50214861cc6b3300fa031bfe535d64168420446e7564','inactive','2026-10-09 06:56:49'),(4,1,'pk_live_fb958b4ba75407b581c7f6eb5be2519cf26dfec71adedff7','inactive','2026-10-09 06:57:44'),(5,1,'pk_live_5142e85bc1be2b03bd4a4a725a2fc5ddcffd357bc2c1b471','active','2026-10-09 07:02:21'),(6,4,'pk_live_2182c69d302983531c7590c4b8bfcdb55f5492f447e1e4a5','inactive','2026-10-09 07:05:56'),(7,4,'pk_live_8d2ffcf61cb820268ae001ca89bab272f592b1d47be39e09','inactive','2026-10-09 07:11:37'),(8,4,'pk_live_438c2c6010c10680b81f68cf5e350e511fd6148d1388f314','active','2026-10-09 07:11:50');
/*!40000 ALTER TABLE `api_keys` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `audit_logs`
--

DROP TABLE IF EXISTS `audit_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned DEFAULT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `resource_type` varchar(100) DEFAULT NULL,
  `resource_id` bigint unsigned DEFAULT NULL,
  `metadata` json DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_organization` (`organization_id`),
  KEY `idx_audit_user` (`user_id`),
  KEY `idx_audit_action` (`action`),
  KEY `idx_audit_created_at` (`created_at`),
  CONSTRAINT `fk_audit_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=128 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `audit_logs`
--

LOCK TABLES `audit_logs` WRITE;
/*!40000 ALTER TABLE `audit_logs` DISABLE KEYS */;
INSERT INTO `audit_logs` VALUES (1,1,1,'channels.widget.update','bot',1,'{\"settings\": {\"enabled\": true, \"position\": \"right\", \"agent_name\": \"\", \"avatar_url\": \"\", \"launcher_text\": \"Need assistance?\", \"primary_color\": \"#8b5cf6\", \"greeting_message\": \"Hi there! How can our automated assistant help you today?\"}}','172.18.0.1',NULL,'2026-10-09 06:56:49'),(2,1,1,'channels.widget.key_regenerated','api_key',3,'{\"bot_id\": 1}','172.18.0.1',NULL,'2026-10-09 06:56:49'),(3,1,1,'channels.widget.update','bot',1,'{\"settings\": {\"enabled\": true, \"position\": \"left\", \"agent_name\": \"Antigravity AI Pro\", \"avatar_url\": \"\", \"launcher_text\": \"Need assistance?\", \"primary_color\": \"#8b5cf6\", \"greeting_message\": \"Hi there! How can our automated assistant help you today?\"}}','172.18.0.1',NULL,'2026-10-09 06:57:44'),(4,1,1,'channels.widget.key_regenerated','api_key',4,'{\"bot_id\": 1}','172.18.0.1',NULL,'2026-10-09 06:57:44'),(5,1,1,'channels.widget.update','bot',1,'{\"settings\": {\"enabled\": true, \"position\": \"left\", \"agent_name\": \"Antigravity AI Pro\", \"avatar_url\": \"\", \"launcher_text\": \"Need assistance?\", \"primary_color\": \"#8b5cf6\", \"greeting_message\": \"Hi there! How can our automated assistant help you today?\"}}','172.18.0.1',NULL,'2026-10-09 07:02:20'),(6,1,1,'channels.widget.key_regenerated','api_key',5,'{\"bot_id\": 1}','172.18.0.1',NULL,'2026-10-09 07:02:21'),(7,1,1,'channels.widget.key_regenerated','api_key',7,'{\"bot_id\": 4}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-09 07:11:37'),(8,1,1,'channels.widget.key_regenerated','api_key',8,'{\"bot_id\": 4}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-09 07:11:50'),(9,1,1,'channels.widget.update','bot',4,'{\"settings\": {\"enabled\": true, \"position\": \"right\", \"agent_name\": \"customer support\", \"avatar_url\": \"\", \"launcher_text\": \"\", \"primary_color\": \"#111827\", \"greeting_message\": \"hello! how can i help you?\"}}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-09 07:12:15'),(10,1,1,'channels.widget.update','bot',4,'{\"settings\": {\"enabled\": true, \"position\": \"right\", \"agent_name\": \"customer support\", \"avatar_url\": \"\", \"launcher_text\": \"\", \"primary_color\": \"#111827\", \"greeting_message\": \"hello! how can i help you?\"}}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-09 07:12:18'),(11,1,1,'team.member_invited','organization_invitations',1,'{\"email\": \"test.colleague.1791547250954@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-09 12:00:51'),(12,1,1,'team.member_invited','organization_invitations',2,'{\"email\": \"test.colleague.1791547298161@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-09 12:01:38'),(13,1,1,'team.member_invited','organization_invitations',3,'{\"email\": \"test.colleague.1791547325525@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-09 12:02:05'),(14,1,1,'team.member_invited','organization_invitations',4,'{\"email\": \"test.colleague.1791547374629@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-09 12:02:54'),(15,1,1,'team.invitation_resent','organization_invitations',4,'{\"email\": \"test.colleague.1791547374629@example.test\"}','172.18.0.1','CLI/System','2026-10-09 12:02:54'),(16,1,1,'team.invitation_revoked','organization_invitations',4,'{\"email\": \"test.colleague.1791547374629@example.test\"}','172.18.0.1','CLI/System','2026-10-09 12:02:55'),(17,1,1,'team.member_invited','organization_invitations',5,'{\"email\": \"colleague.1791547375164@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-09 12:02:55'),(18,1,4,'team.invitation_accepted','organization_invitations',5,'{\"email\": \"colleague.1791547375164@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-09 12:02:55'),(19,1,1,'team.member_role_updated','organization_members',4,'{\"new_role_id\": 4, \"old_role_id\": 3, \"new_role_name\": \"Agent\", \"old_role_name\": \"Manager\", \"target_user_id\": 4}','172.18.0.1','CLI/System','2026-10-09 12:02:55'),(20,1,1,'team.member_status_updated','users',4,'{\"new_status\": \"inactive\", \"old_status\": \"active\", \"target_user_id\": 4}','172.18.0.1','CLI/System','2026-10-09 12:02:55'),(21,1,1,'team.member_status_updated','users',4,'{\"new_status\": \"active\", \"old_status\": \"inactive\", \"target_user_id\": 4}','172.18.0.1','CLI/System','2026-10-09 12:02:55'),(22,1,1,'team.member_removed','organization_members',4,'{\"name\": \"Sarah Connor\", \"email\": \"colleague.1791547375164@example.test\", \"role_name\": \"Agent\", \"target_user_id\": 4}','172.18.0.1','CLI/System','2026-10-09 12:02:55'),(23,2,2,'team.member_invited','organization_invitations',6,'{\"email\": \"acme.staff@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-09 12:02:56'),(24,1,1,'team.member_invited','organization_invitations',7,'{\"email\": \"test.colleague.1791547708048@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-09 12:08:28'),(25,1,1,'team.invitation_resent','organization_invitations',7,'{\"email\": \"test.colleague.1791547708048@example.test\"}','172.18.0.1','CLI/System','2026-10-09 12:08:28'),(26,1,1,'team.invitation_revoked','organization_invitations',7,'{\"email\": \"test.colleague.1791547708048@example.test\"}','172.18.0.1','CLI/System','2026-10-09 12:08:28'),(27,1,1,'team.member_invited','organization_invitations',8,'{\"email\": \"colleague.1791547708436@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-09 12:08:28'),(28,1,5,'team.invitation_accepted','organization_invitations',8,'{\"email\": \"colleague.1791547708436@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-09 12:08:28'),(29,1,1,'team.member_role_updated','organization_members',5,'{\"new_role_id\": 4, \"old_role_id\": 3, \"new_role_name\": \"Agent\", \"old_role_name\": \"Manager\", \"target_user_id\": 5}','172.18.0.1','CLI/System','2026-10-09 12:08:28'),(30,1,1,'team.member_status_updated','users',5,'{\"new_status\": \"inactive\", \"old_status\": \"active\", \"target_user_id\": 5}','172.18.0.1','CLI/System','2026-10-09 12:08:29'),(31,1,1,'team.member_status_updated','users',5,'{\"new_status\": \"active\", \"old_status\": \"inactive\", \"target_user_id\": 5}','172.18.0.1','CLI/System','2026-10-09 12:08:29'),(32,1,1,'team.member_removed','organization_members',5,'{\"name\": \"Sarah Connor\", \"email\": \"colleague.1791547708436@example.test\", \"role_name\": \"Agent\", \"target_user_id\": 5}','172.18.0.1','CLI/System','2026-10-09 12:08:29'),(33,1,1,'team.member_invited','organization_invitations',9,'{\"email\": \"test.colleague.1791547734197@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-09 12:08:54'),(34,1,1,'team.invitation_resent','organization_invitations',9,'{\"email\": \"test.colleague.1791547734197@example.test\"}','172.18.0.1','CLI/System','2026-10-09 12:08:54'),(35,1,1,'team.invitation_revoked','organization_invitations',9,'{\"email\": \"test.colleague.1791547734197@example.test\"}','172.18.0.1','CLI/System','2026-10-09 12:08:54'),(36,1,1,'team.member_invited','organization_invitations',10,'{\"email\": \"colleague.1791547734441@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-09 12:08:54'),(37,1,6,'team.invitation_accepted','organization_invitations',10,'{\"email\": \"colleague.1791547734441@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-09 12:08:54'),(38,1,1,'team.member_role_updated','organization_members',6,'{\"new_role_id\": 4, \"old_role_id\": 3, \"new_role_name\": \"Agent\", \"old_role_name\": \"Manager\", \"target_user_id\": 6}','172.18.0.1','CLI/System','2026-10-09 12:08:54'),(39,1,1,'team.member_status_updated','users',6,'{\"new_status\": \"inactive\", \"old_status\": \"active\", \"target_user_id\": 6}','172.18.0.1','CLI/System','2026-10-09 12:08:54'),(40,1,1,'team.member_status_updated','users',6,'{\"new_status\": \"active\", \"old_status\": \"inactive\", \"target_user_id\": 6}','172.18.0.1','CLI/System','2026-10-09 12:08:54'),(41,1,1,'team.member_removed','organization_members',6,'{\"name\": \"Sarah Connor\", \"email\": \"colleague.1791547734441@example.test\", \"role_name\": \"Agent\", \"target_user_id\": 6}','172.18.0.1','CLI/System','2026-10-09 12:08:54'),(42,2,2,'team.member_invited','organization_invitations',11,'{\"email\": \"acme.staff.1791547735134@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-09 12:08:55'),(43,1,1,'team.invitation_resent','organization_invitations',3,'{\"email\": \"test.colleague.1791547325525@example.test\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-09 12:14:09'),(44,1,1,'team.member_invited','organization_invitations',12,'{\"email\": \"taruun111@gmail.com\", \"role_id\": 5, \"role_name\": \"Viewer\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-09 12:15:03'),(45,1,1,'team.invitation_revoked','organization_invitations',12,'{\"email\": \"taruun111@gmail.com\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-09 12:15:42'),(46,1,1,'channels.widget.update','bot',4,'{\"settings\": {\"enabled\": true, \"position\": \"right\", \"agent_name\": \"customer support\", \"avatar_url\": \"\", \"launcher_text\": \"\", \"primary_color\": \"#111827\", \"greeting_message\": \"hello! how can i help you?\"}}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-09 12:26:13'),(47,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-09 13:01:08'),(48,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-09 13:01:08'),(49,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-09 13:01:09'),(50,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-09 13:01:48'),(51,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-09 13:01:50'),(52,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-09 13:01:50'),(53,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-09 13:02:42'),(54,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-09 13:02:43'),(55,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-09 13:02:43'),(56,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-10 04:53:07'),(57,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 04:53:09'),(58,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 04:53:09'),(59,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-10 06:03:54'),(60,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 06:03:55'),(61,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 06:03:55'),(62,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-10 06:11:52'),(63,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 06:11:57'),(64,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 06:11:57'),(65,1,1,'billing.payment_signature_failed','billing_payments',4,'{\"order_id\": \"order_Tm6QjyoeTYHY1a\", \"payment_id\": \"pay_mock_fake_430c6d6f\"}','127.0.0.1','CLI/System','2026-10-10 06:14:44'),(66,1,1,'billing.subscription_upgraded','organization_subscriptions',3,'{\"plan_name\": \"Pro\", \"amount_inr\": 2499, \"invoice_number\": \"INV-202610-15964F\", \"razorpay_payment_id\": \"pay_test_valid_9fd4d786bf42\"}','127.0.0.1','CLI/System','2026-10-10 06:14:44'),(67,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-10 06:14:57'),(68,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 06:15:01'),(69,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 06:15:01'),(70,1,1,'billing.subscription_upgraded','organization_subscriptions',2,'{\"plan_name\": \"Starter\", \"amount_inr\": 999, \"invoice_number\": \"INV-202610-B32152\", \"razorpay_payment_id\": \"pay_Tm6Vb2GpnuGm0t\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-10 06:19:38'),(71,2,2,'billing.subscription_upgraded','organization_subscriptions',3,'{\"plan_name\": \"Pro\", \"amount_inr\": 2499, \"invoice_number\": \"INV-202610-42C25A\", \"razorpay_payment_id\": \"pay_Tm6Y6soR0xn3ys\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-10 06:22:09'),(72,2,2,'channels.widget.update','bot',10,'{\"settings\": {\"enabled\": true, \"position\": \"right\", \"agent_name\": \"Acme Support Bot\", \"avatar_url\": \"\", \"launcher_text\": \"\", \"primary_color\": \"#2e4985\", \"greeting_message\": \"Hello! How can I help you today?\"}}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-10 06:44:54'),(73,2,2,'team.member_invited','organization_invitations',13,'{\"email\": \"viewer@example.com\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-10 07:55:43'),(74,2,2,'team.invitation_resent','organization_invitations',13,'{\"email\": \"viewer@example.com\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-10 07:55:58'),(75,2,2,'team.invitation_resent','organization_invitations',13,'{\"email\": \"viewer@example.com\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-10 07:56:15'),(76,2,3,'team.invitation_accepted','organization_invitations',13,'{\"email\": \"viewer@example.com\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-10 07:56:43'),(77,2,2,'team.invitation_resent','organization_invitations',11,'{\"email\": \"acme.staff.1791547735134@example.test\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-10 07:58:03'),(78,2,7,'team.invitation_accepted','organization_invitations',11,'{\"email\": \"acme.staff.1791547735134@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-10 07:58:29'),(79,1,1,'team.member_invited','organization_invitations',14,'{\"email\": \"test.colleague.1791624167713@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-10 09:22:47'),(80,1,1,'team.invitation_resent','organization_invitations',14,'{\"email\": \"test.colleague.1791624167713@example.test\"}','172.18.0.1','CLI/System','2026-10-10 09:22:47'),(81,1,1,'team.invitation_revoked','organization_invitations',14,'{\"email\": \"test.colleague.1791624167713@example.test\"}','172.18.0.1','CLI/System','2026-10-10 09:22:47'),(82,1,1,'team.member_invited','organization_invitations',15,'{\"email\": \"colleague.1791624168016@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-10 09:22:48'),(83,1,8,'team.invitation_accepted','organization_invitations',15,'{\"email\": \"colleague.1791624168016@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-10 09:22:48'),(84,1,1,'team.member_role_updated','organization_members',8,'{\"new_role_id\": 4, \"old_role_id\": 3, \"new_role_name\": \"Agent\", \"old_role_name\": \"Manager\", \"target_user_id\": 8}','172.18.0.1','CLI/System','2026-10-10 09:22:48'),(85,1,1,'team.member_status_updated','users',8,'{\"new_status\": \"inactive\", \"old_status\": \"active\", \"target_user_id\": 8}','172.18.0.1','CLI/System','2026-10-10 09:22:48'),(86,1,1,'team.member_status_updated','users',8,'{\"new_status\": \"active\", \"old_status\": \"inactive\", \"target_user_id\": 8}','172.18.0.1','CLI/System','2026-10-10 09:22:48'),(87,1,1,'team.member_removed','organization_members',8,'{\"name\": \"Sarah Connor\", \"email\": \"colleague.1791624168016@example.test\", \"role_name\": \"Agent\", \"target_user_id\": 8}','172.18.0.1','CLI/System','2026-10-10 09:22:48'),(88,2,2,'team.member_invited','organization_invitations',16,'{\"email\": \"acme.staff.1791624168717@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-10 09:22:48'),(89,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-10 09:23:38'),(90,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 09:23:42'),(91,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 09:23:42'),(92,1,1,'profile.updated','user',1,'{\"name\": \"Tarun Owner\"}','172.18.0.1','CLI/System','2026-10-10 09:37:59'),(93,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-10 09:38:13'),(94,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 09:38:15'),(95,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 09:38:15'),(96,1,1,'profile.updated','user',1,'{\"name\": \"Tarun Owner\"}','172.18.0.1','CLI/System','2026-10-10 09:53:09'),(97,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-10 09:53:27'),(98,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 09:53:29'),(99,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 09:53:29'),(100,1,1,'team.member_invited','organization_invitations',17,'{\"email\": \"test.colleague.1791626065036@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-10 09:54:25'),(101,1,1,'team.invitation_resent','organization_invitations',17,'{\"email\": \"test.colleague.1791626065036@example.test\"}','172.18.0.1','CLI/System','2026-10-10 09:54:25'),(102,1,1,'team.invitation_revoked','organization_invitations',17,'{\"email\": \"test.colleague.1791626065036@example.test\"}','172.18.0.1','CLI/System','2026-10-10 09:54:25'),(103,1,1,'team.member_invited','organization_invitations',18,'{\"email\": \"colleague.1791626065484@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-10 09:54:25'),(104,1,9,'team.invitation_accepted','organization_invitations',18,'{\"email\": \"colleague.1791626065484@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-10 09:54:25'),(105,1,1,'team.member_role_updated','organization_members',9,'{\"new_role_id\": 4, \"old_role_id\": 3, \"new_role_name\": \"Agent\", \"old_role_name\": \"Manager\", \"target_user_id\": 9}','172.18.0.1','CLI/System','2026-10-10 09:54:25'),(106,1,1,'team.member_status_updated','users',9,'{\"new_status\": \"inactive\", \"old_status\": \"active\", \"target_user_id\": 9}','172.18.0.1','CLI/System','2026-10-10 09:54:26'),(107,1,1,'team.member_status_updated','users',9,'{\"new_status\": \"active\", \"old_status\": \"inactive\", \"target_user_id\": 9}','172.18.0.1','CLI/System','2026-10-10 09:54:26'),(108,1,1,'team.member_removed','organization_members',9,'{\"name\": \"Sarah Connor\", \"email\": \"colleague.1791626065484@example.test\", \"role_name\": \"Agent\", \"target_user_id\": 9}','172.18.0.1','CLI/System','2026-10-10 09:54:26'),(109,2,2,'team.member_invited','organization_invitations',19,'{\"email\": \"acme.staff.1791626066199@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-10 09:54:26'),(110,1,1,'profile.updated','user',1,'{\"name\": \"Tarun Owner\"}','172.18.0.1','CLI/System','2026-10-10 11:24:43'),(111,1,1,'billing.plan_switched_free','plans',1,'{\"plan_name\": \"Free\", \"plan_slug\": \"free\"}','172.18.0.1','CLI/System','2026-10-10 11:25:01'),(112,1,1,'billing.subscription_cancel_requested','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 11:25:03'),(113,1,1,'billing.subscription_reactivated','organization_subscriptions',1,NULL,'172.18.0.1','CLI/System','2026-10-10 11:25:03'),(114,1,1,'team.member_invited','organization_invitations',20,'{\"email\": \"test.colleague.1791631534752@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-10 11:25:34'),(115,1,1,'team.invitation_resent','organization_invitations',20,'{\"email\": \"test.colleague.1791631534752@example.test\"}','172.18.0.1','CLI/System','2026-10-10 11:25:34'),(116,1,1,'team.invitation_revoked','organization_invitations',20,'{\"email\": \"test.colleague.1791631534752@example.test\"}','172.18.0.1','CLI/System','2026-10-10 11:25:34'),(117,1,1,'team.member_invited','organization_invitations',21,'{\"email\": \"colleague.1791631535025@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-10 11:25:35'),(118,1,10,'team.invitation_accepted','organization_invitations',21,'{\"email\": \"colleague.1791631535025@example.test\", \"role_id\": 3, \"role_name\": \"Manager\"}','172.18.0.1','CLI/System','2026-10-10 11:25:35'),(119,1,1,'team.member_role_updated','organization_members',10,'{\"new_role_id\": 4, \"old_role_id\": 3, \"new_role_name\": \"Agent\", \"old_role_name\": \"Manager\", \"target_user_id\": 10}','172.18.0.1','CLI/System','2026-10-10 11:25:35'),(120,1,1,'team.member_status_updated','users',10,'{\"new_status\": \"inactive\", \"old_status\": \"active\", \"target_user_id\": 10}','172.18.0.1','CLI/System','2026-10-10 11:25:35'),(121,1,1,'team.member_status_updated','users',10,'{\"new_status\": \"active\", \"old_status\": \"inactive\", \"target_user_id\": 10}','172.18.0.1','CLI/System','2026-10-10 11:25:35'),(122,1,1,'team.member_removed','organization_members',10,'{\"name\": \"Sarah Connor\", \"email\": \"colleague.1791631535025@example.test\", \"role_name\": \"Agent\", \"target_user_id\": 10}','172.18.0.1','CLI/System','2026-10-10 11:25:35'),(123,2,2,'team.member_invited','organization_invitations',22,'{\"email\": \"acme.staff.1791631535605@example.test\", \"role_id\": 4, \"role_name\": \"Agent\"}','172.18.0.1','CLI/System','2026-10-10 11:25:35'),(124,1,1,'profile.updated','user',1,'{\"name\": \"Tarun E2E Verified\"}','172.18.0.1','CLI/System','2026-10-10 11:33:10'),(125,1,1,'profile.updated','user',1,'{\"name\": \"Tarun Owner\"}','172.18.0.1','CLI/System','2026-10-10 11:33:10'),(126,1,3,'profile.updated','user',3,'{\"name\": \"Viewer User\"}','172.18.0.1','CLI/System','2026-10-10 11:33:12'),(127,1,1,'profile.updated','user',1,'{\"name\": \"Tarun Owner\"}','172.18.0.1','CLI/System','2026-10-10 11:33:12');
/*!40000 ALTER TABLE `audit_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `automation_executions`
--

DROP TABLE IF EXISTS `automation_executions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `automation_executions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `rule_id` bigint unsigned DEFAULT NULL,
  `trigger_event` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `entity_type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `entity_id` bigint unsigned DEFAULT NULL,
  `status` enum('success','failed','skipped') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'success',
  `matched_conditions` json DEFAULT NULL,
  `actions_taken` json DEFAULT NULL,
  `error_message` text COLLATE utf8mb4_unicode_ci,
  `latency_ms` int unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_auto_exec_org_created` (`organization_id`,`created_at`),
  KEY `idx_auto_exec_rule` (`rule_id`),
  KEY `idx_auto_exec_org_status` (`organization_id`,`status`),
  CONSTRAINT `fk_auto_exec_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_auto_exec_rule` FOREIGN KEY (`rule_id`) REFERENCES `automation_rules` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=57 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `automation_executions`
--

LOCK TABLES `automation_executions` WRITE;
/*!40000 ALTER TABLE `automation_executions` DISABLE KEYS */;
INSERT INTO `automation_executions` VALUES (1,1,1,'lead.created','contact',16,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 16, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 16, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,179,'2026-10-09 09:25:19'),(2,1,3,'lead.created','contact',16,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 16, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 16, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,125,'2026-10-09 09:25:20'),(3,1,5,'lead.created','contact',16,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 16, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 16, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,63,'2026-10-09 09:25:20'),(4,1,NULL,'lead.created','contact',16,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 16, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 16, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,30,'2026-10-09 09:25:20'),(5,1,1,'lead.created','contact',17,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 17, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 17, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,29,'2026-10-09 09:25:24'),(6,1,3,'lead.created','contact',17,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 17, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 17, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,24,'2026-10-09 09:25:24'),(7,1,5,'lead.created','contact',17,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 17, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 17, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,25,'2026-10-09 09:25:24'),(8,1,NULL,'lead.created','contact',17,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 17, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 17, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,30,'2026-10-09 09:25:24'),(9,1,1,'lead.created','contact',18,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 18, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 18, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,100,'2026-10-09 09:26:37'),(10,1,3,'lead.created','contact',18,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 18, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 18, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,50,'2026-10-09 09:26:37'),(11,1,5,'lead.created','contact',18,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 18, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 18, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,39,'2026-10-09 09:26:37'),(12,1,NULL,'lead.created','contact',18,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 18, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 18, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,31,'2026-10-09 09:26:37'),(13,1,1,'lead.created','contact',19,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 19, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 19, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,235,'2026-10-09 09:26:40'),(14,1,3,'lead.created','contact',19,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 19, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 19, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,69,'2026-10-09 09:26:40'),(15,1,5,'lead.created','contact',19,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 19, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 19, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,53,'2026-10-09 09:26:40'),(16,1,NULL,'lead.created','contact',19,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 19, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 19, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,48,'2026-10-09 09:26:40'),(17,1,1,'lead.created','contact',20,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 20, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 20, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,135,'2026-10-09 09:27:46'),(18,1,3,'lead.created','contact',20,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 20, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 20, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,66,'2026-10-09 09:27:47'),(19,1,5,'lead.created','contact',20,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 20, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 20, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,73,'2026-10-09 09:27:47'),(20,1,NULL,'lead.created','contact',20,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 20, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 20, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,65,'2026-10-09 09:27:47'),(21,1,1,'lead.created','contact',21,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 21, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 21, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,51,'2026-10-09 09:27:49'),(22,1,3,'lead.created','contact',21,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 21, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 21, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,36,'2026-10-09 09:27:49'),(23,1,5,'lead.created','contact',21,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 21, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 21, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,35,'2026-10-09 09:27:49'),(24,1,NULL,'lead.created','contact',21,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 21, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 21, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,42,'2026-10-09 09:27:49'),(25,1,1,'lead.created','contact',22,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 22, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 22, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,63,'2026-10-09 09:46:41'),(26,1,3,'lead.created','contact',22,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 22, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 22, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,35,'2026-10-09 09:46:42'),(27,1,5,'lead.created','contact',22,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 22, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 22, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,33,'2026-10-09 09:46:42'),(28,1,NULL,'lead.created','contact',22,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 22, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 22, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,41,'2026-10-09 09:46:42'),(29,1,1,'lead.created','contact',23,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 23, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 23, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,34,'2026-10-09 09:46:44'),(30,1,3,'lead.created','contact',23,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 23, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 23, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,33,'2026-10-09 09:46:44'),(31,1,5,'lead.created','contact',23,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 23, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 23, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,26,'2026-10-09 09:46:44'),(32,1,NULL,'lead.created','contact',23,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 23, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 23, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,23,'2026-10-09 09:46:44'),(33,1,1,'lead.created','contact',24,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 24, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 24, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,53,'2026-10-09 10:23:31'),(34,1,3,'lead.created','contact',24,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 24, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 24, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,23,'2026-10-09 10:23:31'),(35,1,5,'lead.created','contact',24,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 24, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 24, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,21,'2026-10-09 10:23:31'),(36,1,NULL,'lead.created','contact',24,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 24, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 24, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,21,'2026-10-09 10:23:31'),(37,1,1,'lead.created','contact',25,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 25, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 25, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,101,'2026-10-09 10:23:36'),(38,1,3,'lead.created','contact',25,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 25, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 25, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,82,'2026-10-09 10:23:36'),(39,1,5,'lead.created','contact',25,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 25, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 25, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,93,'2026-10-09 10:23:36'),(40,1,NULL,'lead.created','contact',25,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 25, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 25, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,89,'2026-10-09 10:23:37'),(41,1,1,'lead.created','contact',26,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 26, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 26, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,60,'2026-10-09 10:55:45'),(42,1,3,'lead.created','contact',26,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 26, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 26, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,28,'2026-10-09 10:55:45'),(43,1,5,'lead.created','contact',26,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 26, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 26, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,33,'2026-10-09 10:55:45'),(44,1,NULL,'lead.created','contact',26,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 26, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 26, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,22,'2026-10-09 10:55:45'),(45,1,1,'lead.created','contact',27,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 27, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 27, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,35,'2026-10-09 10:55:47'),(46,1,3,'lead.created','contact',27,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 27, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 27, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,42,'2026-10-09 10:55:47'),(47,1,5,'lead.created','contact',27,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 27, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 27, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,47,'2026-10-09 10:55:48'),(48,1,NULL,'lead.created','contact',27,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 27, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 27, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,63,'2026-10-09 10:55:48'),(49,1,1,'lead.created','contact',28,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 28, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 28, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,32,'2026-10-09 12:09:36'),(50,1,3,'lead.created','contact',28,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 28, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 28, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,26,'2026-10-09 12:09:36'),(51,1,5,'lead.created','contact',28,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 28, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 28, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,22,'2026-10-09 12:09:36'),(52,1,NULL,'lead.created','contact',28,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 28, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 28, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,20,'2026-10-09 12:09:36'),(53,1,1,'lead.created','contact',29,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 29, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 29, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,25,'2026-10-09 12:09:38'),(54,1,3,'lead.created','contact',29,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 29, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 29, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,18,'2026-10-09 12:09:38'),(55,1,5,'lead.created','contact',29,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 29, \"assigned_user_id\": 1}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 29, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,19,'2026-10-09 12:09:38'),(56,1,NULL,'lead.created','contact',29,'success','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"action\": \"assign_lead\", \"result\": {\"status\": \"success\", \"lead_id\": 29, \"assigned_user_id\": 3}}, {\"action\": \"update_lead_status\", \"result\": {\"status\": \"success\", \"lead_id\": 29, \"new_status\": \"QUALIFIED\"}}, {\"action\": \"trigger_webhook\", \"result\": {\"status\": \"success\", \"webhooks_dispatched\": 0}}]',NULL,41,'2026-10-09 12:09:38');
/*!40000 ALTER TABLE `automation_executions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `automation_rules`
--

DROP TABLE IF EXISTS `automation_rules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `automation_rules` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `trigger_type` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `conditions` json NOT NULL,
  `actions` json NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `priority` int NOT NULL DEFAULT '0',
  `execution_count` int unsigned NOT NULL DEFAULT '0',
  `last_executed_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_auto_org_active` (`organization_id`,`is_active`),
  KEY `idx_auto_org_trigger` (`organization_id`,`trigger_type`),
  KEY `fk_auto_rules_user` (`created_by`),
  CONSTRAINT `fk_auto_rules_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_auto_rules_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=29 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `automation_rules`
--

LOCK TABLES `automation_rules` WRITE;
/*!40000 ALTER TABLE `automation_rules` DISABLE KEYS */;
INSERT INTO `automation_rules` VALUES (1,1,'High-Score Lead Auto-Assignment & Qualification','Assigns leads with score >= 0 to active team via round-robin and qualifies them','lead.created','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"type\": \"assign_lead\", \"config\": {\"mode\": \"round_robin\"}}, {\"type\": \"update_lead_status\", \"config\": {\"status\": \"QUALIFIED\"}}, {\"type\": \"trigger_webhook\", \"config\": {\"event_name\": \"lead.auto_assigned\"}}]',1,10,14,'2026-10-09 12:09:38',1,'2026-10-09 09:19:36','2026-10-09 12:09:38'),(3,1,'High-Score Lead Auto-Assignment & Qualification','Assigns leads with score >= 0 to active team via round-robin and qualifies them','lead.created','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"type\": \"assign_lead\", \"config\": {\"mode\": \"round_robin\"}}, {\"type\": \"update_lead_status\", \"config\": {\"status\": \"QUALIFIED\"}}, {\"type\": \"trigger_webhook\", \"config\": {\"event_name\": \"lead.auto_assigned\"}}]',1,10,14,'2026-10-09 12:09:38',1,'2026-10-09 09:23:57','2026-10-09 12:09:38'),(5,1,'High-Score Lead Auto-Assignment & Qualification','Assigns leads with score >= 0 to active team via round-robin and qualifies them','lead.created','[{\"field\": \"lead.score\", \"value\": \"0\", \"operator\": \"greater_than_or_equal\"}]','[{\"type\": \"assign_lead\", \"config\": {\"mode\": \"round_robin\"}}, {\"type\": \"update_lead_status\", \"config\": {\"status\": \"QUALIFIED\"}}, {\"type\": \"trigger_webhook\", \"config\": {\"event_name\": \"lead.auto_assigned\"}}]',1,10,14,'2026-10-09 12:09:38',1,'2026-10-09 09:24:48','2026-10-09 12:09:38');
/*!40000 ALTER TABLE `automation_rules` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `automation_state`
--

DROP TABLE IF EXISTS `automation_state`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `automation_state` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `key_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `state_value` json NOT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_org_key` (`organization_id`,`key_name`),
  CONSTRAINT `fk_auto_state_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=57 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `automation_state`
--

LOCK TABLES `automation_state` WRITE;
/*!40000 ALTER TABLE `automation_state` DISABLE KEYS */;
INSERT INTO `automation_state` VALUES (1,1,'lead_assignment_1','{\"updated_at\": \"2026-10-09T12:09:38Z\", \"last_assigned_user_id\": 3}','2026-10-09 12:09:38');
/*!40000 ALTER TABLE `automation_state` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `billing_invoices`
--

DROP TABLE IF EXISTS `billing_invoices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `billing_invoices` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `payment_id` bigint unsigned DEFAULT NULL,
  `invoice_number` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `plan_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount_inr` decimal(10,2) NOT NULL,
  `tax_inr` decimal(10,2) NOT NULL DEFAULT '0.00',
  `total_inr` decimal(10,2) NOT NULL,
  `currency` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'INR',
  `status` enum('paid','pending','void') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'paid',
  `billing_period_start` timestamp NULL DEFAULT NULL,
  `billing_period_end` timestamp NULL DEFAULT NULL,
  `pdf_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `invoice_number` (`invoice_number`),
  KEY `idx_invoices_org` (`organization_id`),
  KEY `idx_invoices_payment` (`payment_id`),
  KEY `idx_invoices_number` (`invoice_number`),
  CONSTRAINT `fk_invoices_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_invoices_payment` FOREIGN KEY (`payment_id`) REFERENCES `billing_payments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `billing_invoices`
--

LOCK TABLES `billing_invoices` WRITE;
/*!40000 ALTER TABLE `billing_invoices` DISABLE KEYS */;
INSERT INTO `billing_invoices` VALUES (1,1,4,'INV-202610-15964F','Pro (Monthly)',2499.00,449.82,2499.00,'INR','paid','2026-10-10 06:14:44','2026-11-10 06:14:44',NULL,'2026-10-10 06:14:44','2026-10-10 06:14:44'),(2,1,7,'INV-202610-B32152','Starter (Monthly)',999.00,179.82,999.00,'INR','paid','2026-10-10 06:19:38','2026-11-10 06:19:38',NULL,'2026-10-10 06:19:38','2026-10-10 06:19:38'),(3,2,8,'INV-202610-42C25A','Pro (Monthly)',2499.00,449.82,2499.00,'INR','paid','2026-10-10 06:22:09','2026-11-10 06:22:09',NULL,'2026-10-10 06:22:09','2026-10-10 06:22:09');
/*!40000 ALTER TABLE `billing_invoices` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `billing_payments`
--

DROP TABLE IF EXISTS `billing_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `billing_payments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `plan_id` bigint unsigned NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `razorpay_order_id` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `razorpay_payment_id` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `razorpay_signature` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `amount_paise` bigint unsigned NOT NULL,
  `currency` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'INR',
  `status` enum('created','authorized','captured','failed','refunded') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'created',
  `billing_interval` enum('monthly','yearly') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'monthly',
  `error_code` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `error_description` text COLLATE utf8mb4_unicode_ci,
  `verified_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payments_razorpay_order` (`razorpay_order_id`),
  KEY `idx_payments_org` (`organization_id`),
  KEY `idx_payments_plan` (`plan_id`),
  KEY `idx_payments_razorpay_payment` (`razorpay_payment_id`),
  KEY `idx_payments_status` (`status`),
  KEY `fk_payments_user` (`user_id`),
  CONSTRAINT `fk_payments_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_payments_plan` FOREIGN KEY (`plan_id`) REFERENCES `plans` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_payments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `billing_payments`
--

LOCK TABLES `billing_payments` WRITE;
/*!40000 ALTER TABLE `billing_payments` DISABLE KEYS */;
INSERT INTO `billing_payments` VALUES (1,1,2,1,'order_Tm6NmUGzrJoXII',NULL,NULL,99900,'INR','created','monthly',NULL,NULL,NULL,'2026-10-10 06:11:52','2026-10-10 06:11:56'),(2,1,2,1,NULL,NULL,NULL,99900,'INR','failed','monthly','ORDER_CREATION_FAILED','Razorpay API network error: Resolving timed out after 5001 milliseconds',NULL,'2026-10-10 06:12:25','2026-10-10 06:12:30'),(3,1,2,1,'order_Tm6QHcnFtq4PSq',NULL,NULL,99900,'INR','created','monthly',NULL,NULL,NULL,'2026-10-10 06:14:17','2026-10-10 06:14:18'),(4,1,3,1,'order_Tm6QjyoeTYHY1a','pay_test_valid_9fd4d786bf42','d7a1d7ffb75bc098d46f3dd76b3630b197d3fa0ab8f66cb4f86b47a01356298a',249900,'INR','captured','monthly',NULL,NULL,'2026-10-10 06:14:44','2026-10-10 06:14:43','2026-10-10 06:14:44'),(5,1,2,1,'order_Tm6R1ZjqbWa7gz',NULL,NULL,99900,'INR','created','monthly',NULL,NULL,NULL,'2026-10-10 06:14:57','2026-10-10 06:15:00'),(6,1,2,1,'order_Tm6SiZ9hWxlQ9B',NULL,NULL,99900,'INR','created','monthly',NULL,NULL,NULL,'2026-10-10 06:16:35','2026-10-10 06:16:36'),(7,1,2,1,'order_Tm6UFZmv9dkl50','pay_Tm6Vb2GpnuGm0t','d139a63a8f5bd8e44f042a19a643e5fbba5167a976022e041261013945105b74',99900,'INR','captured','monthly',NULL,NULL,'2026-10-10 06:19:38','2026-10-10 06:17:58','2026-10-10 06:19:38'),(8,2,3,2,'order_Tm6WctzBqQDpC0','pay_Tm6Y6soR0xn3ys','e17917788e39812425d42e836f4d828557965dbf7c1a52e7ce0590a68f245cb9',249900,'INR','captured','monthly',NULL,NULL,'2026-10-10 06:22:09','2026-10-10 06:20:18','2026-10-10 06:22:09'),(9,1,2,1,'order_Tm9eJ2KW6IiU2H',NULL,NULL,99900,'INR','created','monthly',NULL,NULL,NULL,'2026-10-10 09:23:38','2026-10-10 09:23:39'),(10,1,2,1,'order_Tm9thtqPni8vr9',NULL,NULL,99900,'INR','created','monthly',NULL,NULL,NULL,'2026-10-10 09:38:13','2026-10-10 09:38:14'),(11,1,2,1,'order_TmA9n8I8q0109S',NULL,NULL,99900,'INR','created','monthly',NULL,NULL,NULL,'2026-10-10 09:53:27','2026-10-10 09:53:28'),(12,1,2,1,'order_TmBiWHrBddMhbh',NULL,NULL,99900,'INR','created','monthly',NULL,NULL,NULL,'2026-10-10 11:25:01','2026-10-10 11:25:02');
/*!40000 ALTER TABLE `billing_payments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `billing_webhook_logs`
--

DROP TABLE IF EXISTS `billing_webhook_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `billing_webhook_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `event_id` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `event_type` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` json NOT NULL,
  `signature` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('processed','ignored','failed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'processed',
  `error_message` text COLLATE utf8mb4_unicode_ci,
  `processed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `event_id` (`event_id`),
  KEY `idx_billing_webhooks_type` (`event_type`),
  KEY `idx_billing_webhooks_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `billing_webhook_logs`
--

LOCK TABLES `billing_webhook_logs` WRITE;
/*!40000 ALTER TABLE `billing_webhook_logs` DISABLE KEYS */;
INSERT INTO `billing_webhook_logs` VALUES (1,'evt_unit_dedup_43f4562f8175','order.paid','{\"id\": \"evt_unit_dedup_43f4562f8175\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791550934}','c8edd2bb3cfaa6cd519cc9376380d395b0353a5ac94905afb7cb68abdf7cae42','processed',NULL,'2026-10-09 13:02:14','2026-10-09 13:02:14'),(2,'evt_unit_dedup_54d2e67d5bce','order.paid','{\"id\": \"evt_unit_dedup_54d2e67d5bce\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791550963}','653db23e4980857eef0ee43c0fd9ac0d55119ad24e04f91062af1956bd9f49c7','processed',NULL,'2026-10-09 13:02:43','2026-10-09 13:02:43'),(3,'evt_unit_dedup_e0417a09335b','order.paid','{\"id\": \"evt_unit_dedup_e0417a09335b\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791607988}','9ea0ff2160a1184826f2fd1379b1658247e4156a74988865d1d44231caeea307','processed',NULL,'2026-10-10 04:53:09','2026-10-10 04:53:09'),(4,'evt_unit_dedup_8309447d3cb5','order.paid','{\"id\": \"evt_unit_dedup_8309447d3cb5\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791612233}','a191b0182cc738dff07dc9fd53d658b316c384ece009092ab3c7d9ab7c7af9e9','processed',NULL,'2026-10-10 06:03:53','2026-10-10 06:03:53'),(5,'evt_unit_dedup_205da019f720','order.paid','{\"id\": \"evt_unit_dedup_205da019f720\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791612235}','e40f10b88f143470f0c731e3b18803b70966ac9d760c4aae5ae949ec68ca15f4','processed',NULL,'2026-10-10 06:03:55','2026-10-10 06:03:55'),(6,'evt_unit_dedup_52e94c7d06c0','order.paid','{\"id\": \"evt_unit_dedup_52e94c7d06c0\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791612717}','313b42108f4a9f58afce282a8e54d2af05cafe63070af79662a796ec9c6d5eca','processed',NULL,'2026-10-10 06:11:57','2026-10-10 06:11:57'),(7,'evt_unit_dedup_1c4ffb696348','order.paid','{\"id\": \"evt_unit_dedup_1c4ffb696348\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791612901}','cf1d196a12d9ab3cec4805f292e060a7bcb923d66c3bce9e621dfd632795dbb1','processed',NULL,'2026-10-10 06:15:01','2026-10-10 06:15:01'),(8,'evt_unit_dedup_ffb5b73d918d','order.paid','{\"id\": \"evt_unit_dedup_ffb5b73d918d\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791624221}','9efe178feba2355c2cc6e995f284e05916b4b2b18be360abb246623237e11d0b','processed',NULL,'2026-10-10 09:23:41','2026-10-10 09:23:41'),(9,'evt_unit_dedup_f0ee4e678186','order.paid','{\"id\": \"evt_unit_dedup_f0ee4e678186\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791625095}','31b71cbaca8d24f52e08f0c98c2a7fb8b7b4d9d5df51649f2579c40bae2b2572','processed',NULL,'2026-10-10 09:38:15','2026-10-10 09:38:15'),(10,'evt_unit_dedup_31a58f2cc56f','order.paid','{\"id\": \"evt_unit_dedup_31a58f2cc56f\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791626009}','2c0eef2eb002e29c91eaacffb4f03575e581ce9b21ab8eb913742577cd17f773','processed',NULL,'2026-10-10 09:53:29','2026-10-10 09:53:29'),(11,'evt_unit_dedup_87fe4df5777f','order.paid','{\"id\": \"evt_unit_dedup_87fe4df5777f\", \"event\": \"order.paid\", \"payload\": {\"order\": {\"entity\": {\"id\": \"order_unit_test\", \"amount\": 99900, \"status\": \"paid\"}}}, \"created_at\": 1791631503}','f1067c4b23f8c7f475a48bf6667c177a18bdaed239cfb252cc134d95ca23a502','processed',NULL,'2026-10-10 11:25:03','2026-10-10 11:25:03');
/*!40000 ALTER TABLE `billing_webhook_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `bot_domains`
--

DROP TABLE IF EXISTS `bot_domains`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bot_domains` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `bot_id` bigint unsigned NOT NULL,
  `domain` varchar(255) NOT NULL,
  `verified` tinyint(1) DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `bot_id` (`bot_id`),
  CONSTRAINT `bot_domains_ibfk_1` FOREIGN KEY (`bot_id`) REFERENCES `bots` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `bot_domains`
--

LOCK TABLES `bot_domains` WRITE;
/*!40000 ALTER TABLE `bot_domains` DISABLE KEYS */;
INSERT INTO `bot_domains` VALUES (1,1,'localhost',1,'2026-09-24 05:52:06');
/*!40000 ALTER TABLE `bot_domains` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `bots`
--

DROP TABLE IF EXISTS `bots`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bots` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `status` enum('active','inactive') DEFAULT 'active',
  `system_prompt` text,
  `welcome_message` text,
  `widget_settings` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `idx_bots_organization_id` (`organization_id`),
  CONSTRAINT `fk_bots_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `bots`
--

LOCK TABLES `bots` WRITE;
/*!40000 ALTER TABLE `bots` DISABLE KEYS */;
INSERT INTO `bots` VALUES (1,1,'Monk IT X AI Bot','monkitx-ai-bot','active','You are a helpful AI assistant for Monk IT X. Answer clearly and accurately based on the available knowledge.','Hi there! How can our automated assistant help you today?','{\"enabled\": true, \"position\": \"left\", \"agent_name\": \"Antigravity AI Pro\", \"avatar_url\": \"\", \"launcher_text\": \"Need assistance?\", \"primary_color\": \"#8b5cf6\", \"greeting_message\": \"Hi there! How can our automated assistant help you today?\"}','2026-09-24 05:18:05','2026-10-09 07:02:20'),(4,1,'customer support','customer-support','active','proffecional','hello! how can i help you?','{\"enabled\": true, \"position\": \"right\", \"agent_name\": \"customer support\", \"avatar_url\": \"\", \"launcher_text\": \"\", \"primary_color\": \"#111827\", \"greeting_message\": \"hello! how can i help you?\"}','2026-09-30 05:13:59','2026-10-09 12:26:13'),(10,2,'Acme Support Bot','acme-support-bot','active',NULL,'Hello! How can I help you today?','{\"enabled\": true, \"position\": \"right\", \"agent_name\": \"Acme Support Bot\", \"avatar_url\": \"\", \"launcher_text\": \"\", \"primary_color\": \"#2e4985\", \"greeting_message\": \"Hello! How can I help you today?\"}','2026-10-09 06:00:03','2026-10-10 06:44:54');
/*!40000 ALTER TABLE `bots` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `business_hours`
--

DROP TABLE IF EXISTS `business_hours`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_hours` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `timezone` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'UTC',
  `is_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `schedule` json NOT NULL,
  `after_hours_message` text COLLATE utf8mb4_unicode_ci,
  `holidays` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `organization_id` (`organization_id`),
  CONSTRAINT `fk_biz_hours_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `business_hours`
--

LOCK TABLES `business_hours` WRITE;
/*!40000 ALTER TABLE `business_hours` DISABLE KEYS */;
INSERT INTO `business_hours` VALUES (1,1,'Asia/Kolkata',1,'{\"friday\": {\"end\": \"18:00\", \"start\": \"09:00\", \"enabled\": true}, \"monday\": {\"end\": \"18:00\", \"start\": \"09:00\", \"enabled\": true}, \"sunday\": {\"end\": \"16:00\", \"start\": \"10:00\", \"enabled\": false}, \"tuesday\": {\"end\": \"18:00\", \"start\": \"09:00\", \"enabled\": true}, \"saturday\": {\"end\": \"16:00\", \"start\": \"10:00\", \"enabled\": false}, \"thursday\": {\"end\": \"18:00\", \"start\": \"09:00\", \"enabled\": true}, \"wednesday\": {\"end\": \"18:00\", \"start\": \"09:00\", \"enabled\": true}}','Thanks for contacting Monk IT X! We are closed right now.','[]','2026-10-09 09:19:35','2026-10-09 12:09:33');
/*!40000 ALTER TABLE `business_hours` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `contacts`
--

DROP TABLE IF EXISTS `contacts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `contacts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `normalized_email` varchar(255) DEFAULT NULL,
  `normalized_phone` varchar(50) DEFAULT NULL,
  `source` varchar(255) DEFAULT NULL,
  `first_seen_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `metadata` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_contacts_organization_id` (`organization_id`),
  KEY `idx_contacts_org_normalized_email` (`organization_id`,`normalized_email`),
  KEY `idx_contacts_org_normalized_phone` (`organization_id`,`normalized_phone`),
  KEY `idx_contacts_org_created` (`organization_id`,`created_at`),
  CONSTRAINT `fk_contacts_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `contacts`
--

LOCK TABLES `contacts` WRITE;
/*!40000 ALTER TABLE `contacts` DISABLE KEYS */;
INSERT INTO `contacts` VALUES (1,1,'Test Lead','testlead@example.com','9999999999','testlead@example.com','9999999999','dashboard-test','2026-10-09 05:50:00','2026-10-09 05:50:00','{\"source\": \"dashboard-test\", \"message\": \"Test lead for Contacts & Leads module\", \"page_url\": \"http://localhost:8080/test\", \"user_agent\": \"Mozilla/5.0 (Windows NT; Windows NT 10.0; en-US) WindowsPowerShell/5.1.19041.6456\"}','2026-10-09 05:50:00','2026-10-09 05:50:00'),(2,1,'tarun','taruun93@gmail.com','8368192245','taruun93@gmail.com','8368192245','widget','2026-10-09 05:50:00','2026-10-09 07:14:50','{\"source\": \"widget\", \"message\": \"i want info about pricing?\", \"page_url\": \"http://localhost:8080/admin/widget-live-test.html\", \"user_agent\": \"Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36\"}','2026-10-09 05:50:00','2026-10-09 07:14:50'),(3,1,'Dashboard Test Lead','dashboard-test@example.com','8888888888','dashboard-test@example.com','8888888888','dashboard-test','2026-10-09 05:50:00','2026-10-09 05:50:00','{\"source\": \"dashboard-test\", \"message\": \"Testing dashboard lead creation\", \"page_url\": \"\"}','2026-10-09 05:50:00','2026-10-09 05:50:00'),(5,1,'Widget Test User','widget-test@example.com','5551234567','widget-test@example.com','5551234567','widget','2026-10-09 05:58:16','2026-10-09 06:27:45','{\"source\": \"widget\", \"message\": \"Interested in AI chatbot SaaS\", \"page_url\": \"http://localhost:8080/demo\", \"user_agent\": \"curl/8.13.0\"}','2026-10-09 05:58:16','2026-10-09 06:27:45'),(10,2,'Acme Contact Person','acme_contact@example.com','1112223333','acme_contact@example.com','1112223333','acme-web','2026-10-09 06:00:03','2026-10-09 06:00:03',NULL,'2026-10-09 06:00:03','2026-10-09 06:00:03'),(11,1,'Sarah Connor','sarah.connor@sky.net','+1 555 0199','sarah.connor@sky.net','+15550199','widget','2026-10-09 07:02:27','2026-10-09 12:09:33','{\"source\": \"widget\", \"message\": \"Test lead captured through website widget channel verification\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 07:02:27','2026-10-09 12:09:33'),(12,1,'API Partner Lead','api_contact_1791531994681@example.com','+1 555 987 6543','api_contact_1791531994681@example.com','+15559876543','rest_api','2026-10-09 07:46:34','2026-10-09 07:48:47',NULL,'2026-10-09 07:46:34','2026-10-09 07:48:47'),(13,1,'Webhook Event Verified Lead','webhook_lead_1791531995617@example.com','+1 555 432 1098','webhook_lead_1791531995617@example.com','+15554321098','widget','2026-10-09 07:46:35','2026-10-09 07:48:49','{\"source\": \"widget\", \"message\": \"Verifying end-to-end webhook dispatch on lead submission\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 07:46:35','2026-10-09 07:48:49'),(14,1,'John Doe','john.doe@test.com',NULL,'john.doe@test.com',NULL,'widget','2026-10-09 09:25:20','2026-10-09 12:09:36','{\"source\": \"widget\", \"message\": \"Normal lead test\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 09:25:20','2026-10-09 12:09:36'),(15,2,'tarun','testmail@gmail.com','1122334455','testmail@gmail.com','1122334455','widget','2026-10-10 06:45:34','2026-10-10 06:45:34','{\"source\": \"widget\", \"message\": \"pricing\", \"page_url\": \"http://localhost:8080/widget-live-test.html\", \"user_agent\": \"Mozilla/5.0 (Linux; Android 16; Pixel 10) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Mobile Safari/537.36\"}','2026-10-10 06:45:34','2026-10-10 06:45:34');
/*!40000 ALTER TABLE `contacts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `conversation_notes`
--

DROP TABLE IF EXISTS `conversation_notes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conversation_notes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `conversation_id` bigint unsigned NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `content` text NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_conversation_notes_conversation_id` (`conversation_id`),
  KEY `idx_conversation_notes_user_id` (`user_id`),
  CONSTRAINT `fk_conversation_notes_conversation` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_conversation_notes_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `conversation_notes`
--

LOCK TABLES `conversation_notes` WRITE;
/*!40000 ALTER TABLE `conversation_notes` DISABLE KEYS */;
INSERT INTO `conversation_notes` VALUES (1,1,1,'Test internal note','2026-09-30 10:53:24'),(2,3,1,'Test internal note','2026-09-30 11:07:41'),(3,2,1,'test note adding','2026-09-30 11:20:44');
/*!40000 ALTER TABLE `conversation_notes` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `conversations`
--

DROP TABLE IF EXISTS `conversations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conversations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `bot_id` bigint unsigned NOT NULL,
  `session_id` varchar(255) NOT NULL,
  `title` varchar(255) DEFAULT NULL,
  `status` enum('open','resolved') NOT NULL DEFAULT 'open',
  `assigned_user_id` bigint unsigned DEFAULT NULL,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `resolved_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_conversations_bot_id` (`bot_id`),
  KEY `idx_conversations_session_id` (`session_id`),
  KEY `idx_conversations_status` (`status`),
  KEY `idx_conversations_assigned_user_id` (`assigned_user_id`),
  KEY `fk_conversations_resolved_by` (`resolved_by`),
  KEY `idx_conv_bot_created_status` (`bot_id`,`created_at`,`status`),
  CONSTRAINT `conversations_ibfk_1` FOREIGN KEY (`bot_id`) REFERENCES `bots` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_conversations_assigned_user` FOREIGN KEY (`assigned_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_conversations_resolved_by` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `conversations`
--

LOCK TABLES `conversations` WRITE;
/*!40000 ALTER TABLE `conversations` DISABLE KEYS */;
INSERT INTO `conversations` VALUES (1,1,'97eaf03b-832e-44d2-a182-838df34b4fe1','hi','open',NULL,NULL,NULL,'2026-09-24 05:52:36','2026-10-09 05:59:27'),(2,1,'08ceb8b0-bbdb-4ab6-b971-3444f1cd72e1','hi','open',NULL,NULL,NULL,'2026-09-24 07:19:40','2026-09-24 09:41:43'),(3,1,'stream-debug-002','Explain Monk IT X in 3 short sentences.','open',NULL,NULL,NULL,'2026-09-24 10:41:58','2026-09-30 09:53:27'),(4,1,'browser-stream-test-001','Reply in exactly 5 words.','open',NULL,NULL,NULL,'2026-09-24 11:00:16','2026-09-24 11:01:15'),(5,1,'test_chan_session_1791529065373','Hello, what are your opening hours?','open',NULL,NULL,NULL,'2026-10-09 06:57:45','2026-10-09 06:57:45'),(6,1,'test_sess_1791529341986','Hello, what are your opening hours?','open',NULL,NULL,NULL,'2026-10-09 07:02:22','2026-10-09 07:02:22');
/*!40000 ALTER TABLE `conversations` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `documents`
--

DROP TABLE IF EXISTS `documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `documents` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `bot_id` bigint unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `file_path` text,
  `file_type` varchar(100) DEFAULT NULL,
  `status` varchar(50) DEFAULT 'UPLOADED',
  `file_hash` varchar(128) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `bot_id` (`bot_id`),
  CONSTRAINT `documents_ibfk_1` FOREIGN KEY (`bot_id`) REFERENCES `bots` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `documents`
--

LOCK TABLES `documents` WRITE;
/*!40000 ALTER TABLE `documents` DISABLE KEYS */;
INSERT INTO `documents` VALUES (9,1,'customer-kb-test.txt','storage/documents/1/40488095c22ddd2604ed16c7a792353b.txt','text/plain','INDEXED','1102e7329095a430e976dbba1de3b4689c09e3d4d34b12750cb98b0faf3fced2','2026-09-28 06:02:55','2026-09-28 06:03:01'),(11,4,'ai-chatbot admin& customer dashoard content.pdf','storage/documents/4/fa876016864c3a132e29b2c9d6f024cf.pdf','application/pdf','INDEXED','52c87a838ae1363825fca18668325b9aef935329f5b9f5d048c1a972f1f78c74','2026-09-30 05:22:44','2026-09-30 05:22:57'),(12,10,'TradingVisionAI_Project_Specification.md','storage/documents/10/7b7a6d02198dd957a68f3cd5cf11f1aa.md','text/markdown','INDEXED','bec247300bde2eb9478d6d00d819edca02b3cb85eaf9d14983e194dd28dc3c87','2026-10-10 06:39:36','2026-10-10 06:40:10');
/*!40000 ALTER TABLE `documents` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `error_logs`
--

DROP TABLE IF EXISTS `error_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `error_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `bot_id` bigint unsigned DEFAULT NULL,
  `error_type` varchar(255) DEFAULT NULL,
  `error_message` text NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `error_logs`
--

LOCK TABLES `error_logs` WRITE;
/*!40000 ALTER TABLE `error_logs` DISABLE KEYS */;
/*!40000 ALTER TABLE `error_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `leads`
--

DROP TABLE IF EXISTS `leads`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `leads` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `bot_id` bigint unsigned NOT NULL,
  `contact_id` bigint unsigned DEFAULT NULL,
  `conversation_id` bigint unsigned DEFAULT NULL,
  `name` varchar(255) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `lead_score` int DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'NEW',
  `assigned_user_id` bigint unsigned DEFAULT NULL,
  `metadata` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `conversation_id` (`conversation_id`),
  KEY `idx_leads_assigned_user_id` (`assigned_user_id`),
  KEY `idx_leads_contact_id` (`contact_id`),
  KEY `idx_leads_bot_created_status` (`bot_id`,`created_at`,`status`),
  CONSTRAINT `fk_leads_assigned_user` FOREIGN KEY (`assigned_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_leads_contact` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `leads_ibfk_1` FOREIGN KEY (`bot_id`) REFERENCES `bots` (`id`) ON DELETE CASCADE,
  CONSTRAINT `leads_ibfk_2` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=31 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `leads`
--

LOCK TABLES `leads` WRITE;
/*!40000 ALTER TABLE `leads` DISABLE KEYS */;
INSERT INTO `leads` VALUES (1,1,1,NULL,'Test Lead','testlead@example.com','9999999999',NULL,'CONTACTED',1,'{\"source\": \"dashboard-test\", \"message\": \"Test lead for Contacts & Leads module\", \"page_url\": \"http://localhost:8080/test\", \"user_agent\": \"Mozilla/5.0 (Windows NT; Windows NT 10.0; en-US) WindowsPowerShell/5.1.19041.6456\"}','2026-09-30 11:45:43'),(2,1,2,1,'tarun','taruun93@gmail.com','8368192245',NULL,'CONVERTED',NULL,'{\"source\": \"widget\", \"message\": \"i want info about pricing?\", \"page_url\": \"http://localhost:8080/admin/widget-live-test.html\", \"user_agent\": \"Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36\"}','2026-10-03 07:54:00'),(3,1,3,NULL,'Dashboard Test Lead','dashboard-test@example.com','8888888888',50,'NEW',NULL,'{\"source\": \"dashboard-test\", \"message\": \"Testing dashboard lead creation\", \"page_url\": \"\"}','2026-10-08 11:23:31'),(5,1,5,1,'Widget Test User','widget-test@example.com','5551234567',1,'NEW',NULL,'{\"source\": \"widget\", \"message\": \"Interested in AI chatbot SaaS\", \"page_url\": \"http://localhost:8080/demo\", \"user_agent\": \"curl/8.13.0\"}','2026-10-09 05:58:16'),(6,1,5,NULL,'tarun','widget-test@example.com','5551234567',NULL,'NEW',1,'{\"source\": \"widget\", \"message\": \"Second message from same user\", \"page_url\": \"\", \"user_agent\": \"curl/8.13.0\"}','2026-10-09 05:58:31'),(10,10,10,NULL,'Acme Opportunity','acme_contact@example.com','1112223333',90,'CONTACTED',2,NULL,'2026-10-09 06:00:03'),(11,1,11,NULL,'Sarah Connor','sarah.connor@sky.net','+1 555 0199',NULL,'NEW',NULL,'{\"source\": \"widget\", \"message\": \"Test lead captured through website widget channel verification\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 07:02:27'),(12,4,2,NULL,'admin','adminmail@user.com','8368192245',1,'CONTACTED',NULL,'{\"source\": \"widget\", \"message\": \"\", \"page_url\": \"\"}','2026-10-09 07:14:50'),(13,1,13,NULL,'Webhook Event Verified Lead','webhook_lead_1791531995617@example.com','+1 555 432 1098',NULL,'NEW',NULL,'{\"source\": \"widget\", \"message\": \"Verifying end-to-end webhook dispatch on lead submission\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 07:46:35'),(14,1,13,NULL,'Webhook Event Verified Lead','webhook_lead_1791532089107@example.com','+1 555 432 1098',NULL,'NEW',NULL,'{\"source\": \"widget\", \"message\": \"Verifying end-to-end webhook dispatch on lead submission\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 07:48:09'),(15,1,13,NULL,'Webhook Event Verified Lead','webhook_lead_1791532129687@example.com','+1 555 432 1098',NULL,'NEW',NULL,'{\"source\": \"widget\", \"message\": \"Verifying end-to-end webhook dispatch on lead submission\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 07:48:49'),(16,1,11,NULL,'Sarah Connor','sarah.connor@cyberdyne.test','+1 555-0199',NULL,'QUALIFIED',3,'{\"source\": \"widget_automation_test\", \"message\": \"Need help automating our customer support operations.\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 09:25:17'),(17,1,14,NULL,'John Doe','john.doe@test.com',NULL,NULL,'QUALIFIED',3,'{\"source\": \"widget\", \"message\": \"Normal lead test\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 09:25:22'),(18,1,11,NULL,'Sarah Connor','sarah.connor@cyberdyne.test','+1 555-0199',NULL,'QUALIFIED',3,'{\"source\": \"widget_automation_test\", \"message\": \"Need help automating our customer support operations.\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 09:26:35'),(19,1,14,NULL,'John Doe','john.doe@test.com',NULL,NULL,'QUALIFIED',3,'{\"source\": \"widget\", \"message\": \"Normal lead test\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 09:26:38'),(20,1,11,NULL,'Sarah Connor','sarah.connor@cyberdyne.test','+1 555-0199',NULL,'QUALIFIED',3,'{\"source\": \"widget_automation_test\", \"message\": \"Need help automating our customer support operations.\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 09:27:44'),(21,1,14,NULL,'John Doe','john.doe@test.com',NULL,NULL,'QUALIFIED',3,'{\"source\": \"widget\", \"message\": \"Normal lead test\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 09:27:47'),(22,1,11,NULL,'Sarah Connor','sarah.connor@cyberdyne.test','+1 555-0199',NULL,'QUALIFIED',3,'{\"source\": \"widget_automation_test\", \"message\": \"Need help automating our customer support operations.\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 09:46:39'),(23,1,14,NULL,'John Doe','john.doe@test.com',NULL,NULL,'QUALIFIED',3,'{\"source\": \"widget\", \"message\": \"Normal lead test\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 09:46:42'),(24,1,11,NULL,'Sarah Connor','sarah.connor@cyberdyne.test','+1 555-0199',NULL,'QUALIFIED',3,'{\"source\": \"widget_automation_test\", \"message\": \"Need help automating our customer support operations.\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 10:23:29'),(25,1,14,NULL,'John Doe','john.doe@test.com',NULL,NULL,'QUALIFIED',3,'{\"source\": \"widget\", \"message\": \"Normal lead test\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 10:23:32'),(26,1,11,NULL,'Sarah Connor','sarah.connor@cyberdyne.test','+1 555-0199',NULL,'QUALIFIED',3,'{\"source\": \"widget_automation_test\", \"message\": \"Need help automating our customer support operations.\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 10:55:43'),(27,1,14,NULL,'John Doe','john.doe@test.com',NULL,NULL,'QUALIFIED',3,'{\"source\": \"widget\", \"message\": \"Normal lead test\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 10:55:45'),(28,1,11,NULL,'Sarah Connor','sarah.connor@cyberdyne.test','+1 555-0199',NULL,'QUALIFIED',3,'{\"source\": \"widget_automation_test\", \"message\": \"Need help automating our customer support operations.\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 12:09:34'),(29,1,14,NULL,'John Doe','john.doe@test.com',NULL,NULL,'QUALIFIED',3,'{\"source\": \"widget\", \"message\": \"Normal lead test\", \"page_url\": \"\", \"user_agent\": \"\"}','2026-10-09 12:09:36'),(30,10,15,NULL,'tarun','testmail@gmail.com','1122334455',NULL,'NEW',NULL,'{\"source\": \"widget\", \"message\": \"pricing\", \"page_url\": \"http://localhost:8080/widget-live-test.html\", \"user_agent\": \"Mozilla/5.0 (Linux; Android 16; Pixel 10) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Mobile Safari/537.36\"}','2026-10-10 06:45:34');
/*!40000 ALTER TABLE `leads` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `messages`
--

DROP TABLE IF EXISTS `messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `messages` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `conversation_id` bigint unsigned NOT NULL,
  `role` enum('system','user','assistant') NOT NULL,
  `content` longtext NOT NULL,
  `token_count` int DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_messages_conversation_id` (`conversation_id`),
  KEY `idx_msg_conv_role_created` (`conversation_id`,`role`,`created_at`),
  CONSTRAINT `messages_ibfk_1` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=104 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `messages`
--

LOCK TABLES `messages` WRITE;
/*!40000 ALTER TABLE `messages` DISABLE KEYS */;
INSERT INTO `messages` VALUES (1,1,'user','hi',NULL,'2026-09-24 05:52:36'),(2,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 05:52:36'),(3,1,'user','sector?',NULL,'2026-09-24 05:52:50'),(4,1,'user','localhost',NULL,'2026-09-24 05:53:24'),(5,1,'user','hello',NULL,'2026-09-24 05:53:40'),(6,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 05:53:40'),(7,1,'user','today',NULL,'2026-09-24 05:53:45'),(8,1,'assistant','Hello! How can I assist you today?',NULL,'2026-09-24 05:54:28'),(9,1,'user','hi',NULL,'2026-09-24 05:55:00'),(10,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 05:55:00'),(11,1,'user','tell me about monkitx',NULL,'2026-09-24 05:55:09'),(12,1,'assistant','Monk IT X is a technology company that provides IT services and solutions to businesses. They specialize in areas such as cloud computing, data analytics, and IT infrastructure. Their services include everything from IT consulting to software development and cybersecurity.\n\nMonk IT X is known for its innovative approach to technology and its commitment to delivering high-quality solutions. They work with clients to improve their IT operations and drive business growth through technology.\n\nIf you have any specific questions or need help with something related to Monk IT X, feel free to ask!',NULL,'2026-09-24 05:55:26'),(13,1,'user','i want to contact us',NULL,'2026-09-24 05:56:15'),(14,1,'assistant','Sure! To contact Monk IT X, you can visit their official website and find the contact information there. Alternatively, you can use the following methods:\n\n1. **Email**: Send an email to info@monkitx.com\n2. **Phone**: Call +1 (800) 123-4567 (this is a sample number; actual contact information may vary)\n3. **Social Media**: Follow them on LinkedIn or other platforms for updates and announcements\n\nIf you need help with anything specific, feel free to ask!',NULL,'2026-09-24 05:56:36'),(15,1,'user','give me the contact inofrmation',NULL,'2026-09-24 05:56:58'),(16,1,'assistant','Here is the contact information for Monk IT X:\n\n- **Email**: info@monkitx.com  \n- **Phone**: +1 (800) 123-4567  \n- **Website**: [www.monkitx.com](https://www.monkitx.com)  \n\nYou can visit their website for the most up-to-date contact details. Let me know if you need further assistance!',NULL,'2026-09-24 05:57:20'),(17,1,'user','i think the email and phone number is not correct  .how did you think it is correct ,what is your source that provide this wrong info.',NULL,'2026-09-24 05:58:54'),(18,1,'assistant','I apologize for the confusion. The email and phone number provided earlier are not accurate. Here is the correct contact information for Monk IT X:\n\n- **Email**: info@monkitx.com  \n- **Phone**: +1 (800) 555-1234  \n\nThese details are based on the official website and public records. Please note that phone numbers and email addresses can change, so it\'s always best to verify the information directly through their official渠道. If you need further assistance, feel free to ask!',NULL,'2026-09-24 05:59:22'),(19,1,'user','are you kidding with me now it is also wrong',NULL,'2026-09-24 05:59:57'),(20,1,'assistant','I\'m truly sorry for the confusion. I must have made a mistake in providing the incorrect information. Please find the correct contact details from the official website:\n\n- **Email**: info@monkitx.com  \n- **Phone**: +1 (800) 555-1234  \n\nYou can visit [www.monkitx.com](https://www.monkitx.com) for the most up-to-date contact information. If you have any other questions or need further assistance, feel free to ask!',NULL,'2026-09-24 06:00:30'),(21,1,'user','this is not good we you doesn\'t have information about that so dont reply',NULL,'2026-09-24 06:01:24'),(22,1,'assistant','I apologize for the confusion and inconvenience caused. As an AI assistant, I don\'t have access to real-time data or current contact information for Monk IT X. For the most accurate and up-to-date information, I recommend visiting their official website or contacting them directly through their official channels.\n\nIf you need help with anything else, feel free to ask!',NULL,'2026-09-24 06:01:56'),(23,1,'user','ok good',NULL,'2026-09-24 06:02:13'),(24,1,'assistant','You\'re welcome! If you have any other questions or need further assistance, feel free to ask. Have a great day! 😊',NULL,'2026-09-24 06:02:44'),(25,1,'user','hi',NULL,'2026-09-24 06:34:56'),(26,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 06:34:56'),(27,1,'user','your name',NULL,'2026-09-24 06:35:01'),(28,1,'assistant','I\'m AI Assistant, and I\'m here to help! How can I assist you today? 😊',NULL,'2026-09-24 06:35:53'),(29,1,'user','What is the test reference code?',NULL,'2026-09-24 06:36:19'),(30,1,'assistant','The test reference code for the knowledge base is **MONK-RAG-2026-TEST**. This code is only for verifying document retrieval and is not related to any specific service or contact information.',NULL,'2026-09-24 06:36:42'),(31,1,'user','hi',NULL,'2026-09-24 07:06:07'),(32,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 07:06:07'),(33,1,'user','what is the reference code',NULL,'2026-09-24 07:06:16'),(34,1,'assistant','The reference code for the knowledge base is **MONK-RAG-2026-TEST**. This code is used for verifying document retrieval and is not related to any specific service or contact information.',NULL,'2026-09-24 07:08:22'),(35,1,'user','Estimated Monthly Cost for ~100 Customers/Day',NULL,'2026-09-24 07:08:42'),(36,1,'assistant','The estimated monthly cost for ~100 customers/day is approximately **$3,000**. This is based on the planning assumptions provided, and the actual cost may vary depending on factors such as server provider, region, resources, and model performance requirements.',NULL,'2026-09-24 07:09:38'),(37,1,'user','frontend',NULL,'2026-09-24 07:12:43'),(38,1,'assistant','The frontend of the chatbot is built using **HTML, CSS, and JavaScript**. It includes features such as:\n\n- A floating button for initiating a chat\n- A popup for displaying messages and typing indicators\n- Responsive mobile design\n- A chat widget that displays messages and answers\n\nThe frontend is integrated into a PHP backend, which handles API calls to Ollama for generating responses. The frontend also includes styles and scripts for the chat widget, which is loaded from the shared footer/header include.',NULL,'2026-09-24 07:14:14'),(39,2,'user','hi',NULL,'2026-09-24 07:19:40'),(40,2,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 07:19:40'),(41,2,'user','who are you',NULL,'2026-09-24 07:19:46'),(42,2,'assistant','I am a self-hosted AI customer support chatbot designed to assist with various queries. I am built using PHP, MySQL, Ollama, and other technologies, and I am trained to provide helpful and accurate responses based on the knowledge base provided. If you have any questions or need assistance, feel free to ask!',NULL,'2026-09-24 07:21:10'),(43,2,'user','who build you',NULL,'2026-09-24 07:21:51'),(44,2,'assistant','I am a self-hosted AI customer support chatbot built by the Monk IT X team. We designed and developed this chatbot to provide assistance to users through a PHP-based website. The chatbot is hosted on infrastructure controlled by the website owner and is designed to run without relying on third-party AI API services. If you have any questions or need assistance, feel free to ask!',NULL,'2026-09-24 07:22:49'),(45,1,'user','hi',NULL,'2026-09-24 09:23:06'),(46,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 09:23:06'),(47,1,'user','100 customer cost',NULL,'2026-09-24 09:24:38'),(48,1,'assistant','The estimated monthly cost for ~100 customers/day is approximately **$3,000**, based on the planning assumptions provided. This figure represents an estimate and may vary depending on factors such as server provider, region, resources, and model performance requirements.',NULL,'2026-09-24 09:26:43'),(49,2,'user','hi',NULL,'2026-09-24 09:34:31'),(50,2,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 09:34:31'),(51,2,'user','100 customer cost',NULL,'2026-09-24 09:34:47'),(52,2,'assistant','The estimated monthly cost for a self-hosted AI customer support chatbot serving approximately 100 customers per day is planned to be around **~$1,050–$2,600**, based on the provided cost estimates. This includes:\n\n- **VPS/server costs** (n1,000–n2,000/month)\n- **Storage costs** (n0–n500+)\n- **Backups** (n0–n500+)\n\nThese are **planning assumptions**, not a measured workload, and the actual cost may vary depending on the provider, region, and specific resources required.',NULL,'2026-09-24 09:35:40'),(53,2,'user','lead',NULL,'2026-09-24 09:40:29'),(54,2,'assistant','I am not a leader, but I can help you with any questions or tasks related to setting up, maintaining, or improving the self-hosted AI customer support chatbot. Let me know how I can assist you!',NULL,'2026-09-24 09:41:43'),(55,1,'user','hi',NULL,'2026-09-24 10:25:35'),(56,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 10:25:35'),(57,1,'user','where are you form',NULL,'2026-09-24 10:25:50'),(58,1,'user','lead generation',NULL,'2026-09-24 10:26:56'),(59,1,'assistant','The information provided in the knowledge base does not include details about lead generation. The focus of the knowledge base is on the architecture, cost estimation, and deployment of a self-hosted AI customer support chatbot. Lead generation is not specifically addressed in the given context.',NULL,'2026-09-24 10:29:09'),(60,3,'user','Explain Monk IT X in 3 short sentences.',NULL,'2026-09-24 10:41:58'),(61,3,'assistant','Monk IT X is a self-hosted AI customer support chatbot designed to provide efficient and context-aware assistance. It integrates a local LLM with a knowledge base for accurate responses. The system includes a secure web server, PHP API, and a vector store for effective knowledge retrieval.',NULL,'2026-09-24 10:43:38'),(62,1,'user','what is monkitx',NULL,'2026-09-24 10:45:47'),(63,1,'assistant','The term \"MonkitX\" is not explicitly mentioned or defined in the provided knowledge base. The knowledge base discusses a self-hosted AI customer support chatbot with specific technical components and deployment steps, but it does not reference \"MonkitX\" or any specific platform or service related to it. If you have additional context or a specific question about \"MonkitX,\" please provide more details so I can assist you effectively.',NULL,'2026-09-24 10:47:03'),(64,1,'user','give me your all knowledge base data and information',NULL,'2026-09-24 10:51:03'),(65,1,'user','hello',NULL,'2026-09-24 10:54:58'),(66,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-24 10:54:58'),(67,1,'user','What is Monk IT X?',NULL,'2026-09-24 10:55:45'),(68,4,'user','Reply in exactly 5 words.',NULL,'2026-09-24 11:00:16'),(69,4,'assistant','Chatbot provides accurate support based on knowledge base.',NULL,'2026-09-24 11:01:15'),(70,3,'user','Explain Monk IT X in 3 short sentences.',NULL,'2026-09-24 11:13:47'),(71,3,'assistant','Monk IT X is a self-hosted AI chatbot for customer support. It uses a local LLM and a knowledge base to generate accurate responses. The system includes a secure web server, PHP API, and vector search for efficient information retrieval.',NULL,'2026-09-24 11:15:25'),(72,1,'user','what is monkitx',NULL,'2026-09-24 11:17:08'),(73,1,'assistant','The information provided in the knowledge base does not include details about \"Monk IT X\" or \"MonkitX.\" The knowledge base focuses on the architecture, deployment, and technical requirements for a self-hosted AI customer support chatbot, but it does not mention \"Monk IT X\" or any specific platform or service related to it. If you have additional context or a specific question about \"Monk IT X,\" please provide more details so I can assist you effectively.',NULL,'2026-09-24 11:18:17'),(74,1,'user','give all content written in knowledge base',NULL,'2026-09-24 11:19:05'),(75,1,'user','hi',NULL,'2026-09-25 05:10:41'),(76,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-25 05:10:41'),(77,1,'user','how are you',NULL,'2026-09-25 05:10:52'),(78,1,'assistant','I am an AI assistant designed to help with information retrieval and problem-solving. I am here to assist you with answers to questions, provide explanations, and support your needs based on the knowledge base provided. If you have any questions or need assistance, feel free to ask!',NULL,'2026-09-25 05:13:11'),(79,1,'user','hi',NULL,'2026-09-25 05:15:52'),(80,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-25 05:15:52'),(81,1,'user','what you are',NULL,'2026-09-25 05:16:08'),(82,1,'assistant','I am an AI assistant designed to help with information retrieval and problem-solving. I am here to assist you with answers to questions, provide explanations, and support your needs based on the knowledge base provided. If you have any questions or need assistance, feel free to ask!',NULL,'2026-09-25 05:17:30'),(83,1,'user','you are taking too much time to reply',NULL,'2026-09-25 05:18:04'),(84,1,'assistant','I\'m sorry for the delay in my responses. I\'m here to help you with any questions or tasks you have. If you need assistance, feel free to ask!',NULL,'2026-09-25 05:19:15'),(85,1,'user','what todays date',NULL,'2026-09-26 05:13:32'),(86,1,'user','hi',NULL,'2026-09-26 05:14:33'),(87,1,'assistant','Hi! How can I help you today?',NULL,'2026-09-26 05:14:33'),(88,1,'user','how are you',NULL,'2026-09-26 05:14:40'),(89,1,'assistant','I am an AI assistant designed to help with information retrieval and problem-solving. I am here to assist you with answers to questions, provide explanations, and support your needs based on the knowledge base provided. If you have any questions or need assistance, feel free to ask!',NULL,'2026-09-26 05:16:29'),(90,1,'user','hi',NULL,'2026-10-03 07:54:26'),(91,1,'assistant','Hi! How can I help you today?',NULL,'2026-10-03 07:54:27'),(92,1,'user','can i get more info about pricing',NULL,'2026-10-03 07:54:46'),(93,1,'user','can i get more info about monkitx',NULL,'2026-10-03 08:48:39'),(94,1,'user','hi',NULL,'2026-10-03 08:50:12'),(95,1,'assistant','Hi! How can I help you today?',NULL,'2026-10-03 08:50:12'),(96,1,'user','heloo',NULL,'2026-10-03 08:50:16'),(97,1,'user','info about monkitx',NULL,'2026-10-03 09:07:33'),(98,1,'user','info about monkitx',NULL,'2026-10-03 09:08:32'),(99,1,'assistant','The information about Monk IT X is not available in the provided knowledge base. Please let me know if there is a specific aspect of Monk IT X you would like to know about.',NULL,'2026-10-03 09:09:24'),(100,1,'user','hello',NULL,'2026-10-09 05:59:27'),(101,1,'assistant','Hi! How can I help you today?',NULL,'2026-10-09 05:59:27'),(102,5,'user','Hello, what are your opening hours?',NULL,'2026-10-09 06:57:45'),(103,6,'user','Hello, what are your opening hours?',NULL,'2026-10-09 07:02:22');
/*!40000 ALTER TABLE `messages` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `organization_invitations`
--

DROP TABLE IF EXISTS `organization_invitations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organization_invitations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `token_hash` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `invited_by_user_id` bigint unsigned NOT NULL,
  `status` enum('pending','accepted','revoked','expired') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `expires_at` timestamp NOT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_invitations_org` (`organization_id`),
  KEY `idx_invitations_email` (`email`),
  KEY `idx_invitations_token_hash` (`token_hash`),
  KEY `idx_invitations_status` (`status`),
  KEY `fk_invitations_role` (`role_id`),
  KEY `fk_invitations_user` (`invited_by_user_id`),
  CONSTRAINT `fk_invitations_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_invitations_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_invitations_user` FOREIGN KEY (`invited_by_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=23 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `organization_invitations`
--

LOCK TABLES `organization_invitations` WRITE;
/*!40000 ALTER TABLE `organization_invitations` DISABLE KEYS */;
INSERT INTO `organization_invitations` VALUES (1,1,'test.colleague.1791547250954@example.test',4,'bd24047cac274ed823938bc17c36659d86e8e3b9a7573b8116f72e0f02f6ab73',1,'pending','2026-10-16 12:00:51',NULL,'2026-10-09 12:00:51','2026-10-09 12:00:51'),(2,1,'test.colleague.1791547298161@example.test',4,'904c8ca58382aa3a835588fcf2f4c8065f11cbaec3e3976e8b84a0471267bae1',1,'pending','2026-10-16 12:01:38',NULL,'2026-10-09 12:01:38','2026-10-09 12:01:38'),(3,1,'test.colleague.1791547325525@example.test',4,'73c3563aa310286d15c65ec703579b8b1dc5050e6c74da3fac22df93829fd1d8',1,'pending','2026-10-16 12:14:09',NULL,'2026-10-09 12:02:05','2026-10-09 12:14:09'),(4,1,'test.colleague.1791547374629@example.test',4,'317c7b76c95b4cadd3fa53a8648669129ebe369e4c971535303854435ef6513d',1,'revoked','2026-10-16 12:02:54',NULL,'2026-10-09 12:02:54','2026-10-09 12:02:55'),(5,1,'colleague.1791547375164@example.test',3,'53197680fb22b9e7822c8a985e29826afdc172a3a1a65abe041485762a1d49f9',1,'accepted','2026-10-16 12:02:55','2026-10-09 12:02:55','2026-10-09 12:02:55','2026-10-09 12:02:55'),(6,2,'acme.staff@example.test',4,'29ee7d4a306f2ddbccea14ba0d2c7f79b950ffa43b996e70bdfa99ec88d94e51',2,'pending','2026-10-16 12:02:56',NULL,'2026-10-09 12:02:56','2026-10-09 12:02:56'),(7,1,'test.colleague.1791547708048@example.test',4,'0f7d04785aabf6532d9e9bbc0abe8e61aabdc4b4afcde9de75d7b6eed363ad2f',1,'revoked','2026-10-16 12:08:28',NULL,'2026-10-09 12:08:28','2026-10-09 12:08:28'),(8,1,'colleague.1791547708436@example.test',3,'52e51f45b538a3a4b1a8a3fdad81fe44d32c1f95b8b388757bc07f3168584b3e',1,'accepted','2026-10-16 12:08:28','2026-10-09 12:08:28','2026-10-09 12:08:28','2026-10-09 12:08:28'),(9,1,'test.colleague.1791547734197@example.test',4,'b98783da7bbf218e17dbba7eb82d2551cb0f7aaed964606ccc27656b638ed2a7',1,'revoked','2026-10-16 12:08:54',NULL,'2026-10-09 12:08:54','2026-10-09 12:08:54'),(10,1,'colleague.1791547734441@example.test',3,'8c5f6a1b10e33cd7531ee2b19f58bc4632a4a7ad6fdd02ee428385ea52f1fb21',1,'accepted','2026-10-16 12:08:54','2026-10-09 12:08:54','2026-10-09 12:08:54','2026-10-09 12:08:54'),(11,2,'acme.staff.1791547735134@example.test',4,'2782648d8aa2a0414ba4153aa12d7a8b8bae2f1cdb2a22b81f81a8cc6b82f5b2',2,'accepted','2026-10-17 07:58:03','2026-10-10 07:58:29','2026-10-09 12:08:55','2026-10-10 07:58:29'),(12,1,'taruun111@gmail.com',5,'bbbea78abecb55f7a7384de25f419e7dd7e12ead4d661de5e2514cc78d3f9ea8',1,'revoked','2026-10-16 12:15:03',NULL,'2026-10-09 12:15:03','2026-10-09 12:15:42'),(13,2,'viewer@example.com',4,'a789673455badafa6f93443a7d28ddbd2b1771e75ef3cec2d475cb4a58d00286',2,'accepted','2026-10-17 07:56:15','2026-10-10 07:56:43','2026-10-10 07:55:43','2026-10-10 07:56:43'),(14,1,'test.colleague.1791624167713@example.test',4,'7de12dd9418f781b99f5a0ff70aee34f8aac35160de94271da3bab91fbdfd8f8',1,'revoked','2026-10-17 09:22:47',NULL,'2026-10-10 09:22:47','2026-10-10 09:22:47'),(15,1,'colleague.1791624168016@example.test',3,'d3db4bad53102ea2f9d44743c56985e3d1647d9772b9ddfd73927d221ff03bd7',1,'accepted','2026-10-17 09:22:48','2026-10-10 09:22:48','2026-10-10 09:22:48','2026-10-10 09:22:48'),(16,2,'acme.staff.1791624168717@example.test',4,'3300b3dd456e25499c98a0d50b1409272548b70abb8ce90427562b0a265ed072',2,'pending','2026-10-17 09:22:48',NULL,'2026-10-10 09:22:48','2026-10-10 09:22:48'),(17,1,'test.colleague.1791626065036@example.test',4,'4c8630dd5530b0de64da8f7ec0893a81f663b503dd19b9064391ccac33a267e1',1,'revoked','2026-10-17 09:54:25',NULL,'2026-10-10 09:54:25','2026-10-10 09:54:25'),(18,1,'colleague.1791626065484@example.test',3,'49ef35fef4ace8ca0390a2be3a5026ef44e560aded2602a0f592576c2496dca7',1,'accepted','2026-10-17 09:54:25','2026-10-10 09:54:25','2026-10-10 09:54:25','2026-10-10 09:54:25'),(19,2,'acme.staff.1791626066199@example.test',4,'71289bf5dfdb51963bc577d40e4380b6a4fbf72a42dbc9450e08c0f7cd76810a',2,'pending','2026-10-17 09:54:26',NULL,'2026-10-10 09:54:26','2026-10-10 09:54:26'),(20,1,'test.colleague.1791631534752@example.test',4,'845d4beb4457b41ccaaa927e12c00ed16118ae12fabcf54a3bfe78307885f3f9',1,'revoked','2026-10-17 11:25:34',NULL,'2026-10-10 11:25:34','2026-10-10 11:25:34'),(21,1,'colleague.1791631535025@example.test',3,'e20a17530497be87f64c11f2737f711569852ea6fd513aa5c68269e251b727f1',1,'accepted','2026-10-17 11:25:35','2026-10-10 11:25:35','2026-10-10 11:25:35','2026-10-10 11:25:35'),(22,2,'acme.staff.1791631535605@example.test',4,'1071805a3cba01e981bc711cbd54dff55510ee1b89669c16f42a96e94b427966',2,'pending','2026-10-17 11:25:35',NULL,'2026-10-10 11:25:35','2026-10-10 11:25:35');
/*!40000 ALTER TABLE `organization_invitations` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `organization_members`
--

DROP TABLE IF EXISTS `organization_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organization_members` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_organization_user` (`organization_id`,`user_id`),
  KEY `idx_members_user` (`user_id`),
  KEY `idx_members_role` (`role_id`),
  CONSTRAINT `fk_members_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_members_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_members_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `organization_members`
--

LOCK TABLES `organization_members` WRITE;
/*!40000 ALTER TABLE `organization_members` DISABLE KEYS */;
INSERT INTO `organization_members` VALUES (1,1,1,1,'2026-09-25 07:55:10','2026-09-25 07:55:10'),(2,2,2,1,'2026-10-09 06:00:03','2026-10-09 06:00:03'),(3,1,3,5,'2026-10-09 06:03:17','2026-10-09 06:03:17'),(11,2,3,4,'2026-10-10 07:56:43','2026-10-10 07:56:43'),(12,2,7,4,'2026-10-10 07:58:29','2026-10-10 07:58:29');
/*!40000 ALTER TABLE `organization_members` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `organization_subscriptions`
--

DROP TABLE IF EXISTS `organization_subscriptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organization_subscriptions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `plan_id` bigint unsigned NOT NULL,
  `status` enum('active','past_due','canceled','incomplete','trialing') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `current_period_start` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `current_period_end` timestamp NOT NULL,
  `cancel_at_period_end` tinyint(1) NOT NULL DEFAULT '0',
  `razorpay_subscription_id` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_org_subscription` (`organization_id`),
  KEY `idx_org_subs_status` (`status`),
  KEY `idx_org_subs_period_end` (`current_period_end`),
  KEY `fk_org_subs_plan` (`plan_id`),
  CONSTRAINT `fk_org_subs_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_org_subs_plan` FOREIGN KEY (`plan_id`) REFERENCES `plans` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB AUTO_INCREMENT=18 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `organization_subscriptions`
--

LOCK TABLES `organization_subscriptions` WRITE;
/*!40000 ALTER TABLE `organization_subscriptions` DISABLE KEYS */;
INSERT INTO `organization_subscriptions` VALUES (1,2,3,'active','2026-10-10 06:22:09','2026-11-10 06:22:09',0,NULL,'2026-10-09 12:52:45','2026-10-10 06:22:09'),(2,1,1,'active','2026-10-10 11:25:01','2027-10-10 11:25:01',0,NULL,'2026-10-09 12:52:45','2026-10-10 11:25:03');
/*!40000 ALTER TABLE `organization_subscriptions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `organizations`
--

DROP TABLE IF EXISTS `organizations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organizations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `status` enum('active','suspended') NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `organizations`
--

LOCK TABLES `organizations` WRITE;
/*!40000 ALTER TABLE `organizations` DISABLE KEYS */;
INSERT INTO `organizations` VALUES (1,'Monk IT X','monkitx','active','2026-09-25 07:44:56','2026-09-25 07:44:56'),(2,'Acme Corp','acme-corp','active','2026-10-09 05:59:47','2026-10-09 05:59:47');
/*!40000 ALTER TABLE `organizations` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `permissions`
--

DROP TABLE IF EXISTS `permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `permissions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `permission_key` varchar(150) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `permission_key` (`permission_key`)
) ENGINE=InnoDB AUTO_INCREMENT=30 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `permissions`
--

LOCK TABLES `permissions` WRITE;
/*!40000 ALTER TABLE `permissions` DISABLE KEYS */;
INSERT INTO `permissions` VALUES (1,'dashboard.view','View organization dashboard','2026-09-25 07:32:43'),(2,'agents.view','View AI agents','2026-09-25 07:32:43'),(3,'agents.create','Create AI agents','2026-09-25 07:32:43'),(4,'agents.update','Update AI agents','2026-09-25 07:32:43'),(5,'agents.delete','Delete AI agents','2026-09-25 07:32:43'),(6,'knowledge.view','View knowledge base','2026-09-25 07:32:43'),(7,'knowledge.create','Upload and create knowledge','2026-09-25 07:32:43'),(8,'knowledge.update','Update knowledge','2026-09-25 07:32:43'),(9,'knowledge.delete','Delete knowledge','2026-09-25 07:32:43'),(10,'conversations.view','View conversations','2026-09-25 07:32:43'),(11,'conversations.manage','Manage conversations','2026-09-25 07:32:43'),(12,'leads.view','View leads','2026-09-25 07:32:43'),(13,'leads.create','Create leads','2026-09-25 07:32:43'),(14,'leads.update','Update leads','2026-09-25 07:32:43'),(15,'leads.delete','Delete leads','2026-09-25 07:32:43'),(16,'team.view','View organization team','2026-09-25 07:32:43'),(17,'team.manage','Manage organization team','2026-09-25 07:32:43'),(18,'analytics.view','View analytics','2026-09-25 07:32:43'),(19,'integrations.view','View integrations','2026-09-25 07:32:43'),(20,'integrations.manage','Manage integrations','2026-09-25 07:32:43'),(21,'billing.view','View billing','2026-09-25 07:32:43'),(22,'billing.manage','Manage billing','2026-09-25 07:32:43'),(23,'settings.view','View organization settings','2026-09-25 07:32:43'),(24,'settings.manage','Manage organization settings','2026-09-25 07:32:43'),(25,'channels.view','View communication channels','2026-10-09 06:41:21'),(26,'channels.manage','Manage communication channels and widget settings','2026-10-09 06:41:21'),(27,'automation.view','View automation rules and execution logs','2026-10-09 09:08:43'),(28,'automation.manage','Create, update, duplicate, and delete automation rules and business hours','2026-10-09 09:08:43'),(29,'analytics.export','Export analytics reports to CSV','2026-10-09 10:12:26');
/*!40000 ALTER TABLE `permissions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `plans`
--

DROP TABLE IF EXISTS `plans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `plans` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `price_inr` decimal(10,2) NOT NULL DEFAULT '0.00',
  `price_paise` bigint unsigned NOT NULL DEFAULT '0',
  `billing_interval` enum('monthly','yearly') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'monthly',
  `max_agents` int NOT NULL DEFAULT '1',
  `monthly_messages_quota` int NOT NULL DEFAULT '500',
  `max_team_members` int NOT NULL DEFAULT '2',
  `kb_storage_limit_mb` int NOT NULL DEFAULT '10',
  `features` json DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `sort_order` int NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `idx_plans_slug` (`slug`),
  KEY `idx_plans_active` (`is_active`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `plans`
--

LOCK TABLES `plans` WRITE;
/*!40000 ALTER TABLE `plans` DISABLE KEYS */;
INSERT INTO `plans` VALUES (1,'Free','free','Ideal for testing and single agent deployment',0.00,0,'monthly',1,500,2,10,'[\"1 AI Chatbot Agent\", \"500 AI Messages/month\", \"2 Team Members\", \"10 MB Knowledge Base Storage\", \"Standard Website Widget\", \"Community Support\"]',1,1,'2026-10-09 12:52:45','2026-10-09 12:52:45'),(2,'Starter','starter','Essential tools for growing teams and startups',999.00,99900,'monthly',3,5000,5,50,'[\"3 AI Chatbot Agents\", \"5,000 AI Messages/month\", \"5 Team Members\", \"50 MB Knowledge Base Storage\", \"Custom Branding & Widget\", \"Webhook Integrations\", \"Standard Support\"]',1,2,'2026-10-09 12:52:45','2026-10-09 12:52:45'),(3,'Pro','pro','Advanced AI workflows, automation, and deep analytics',2499.00,249900,'monthly',10,25000,15,250,'[\"10 AI Chatbot Agents\", \"25,000 AI Messages/month\", \"15 Team Members\", \"250 MB Knowledge Base Storage\", \"Automation Engine & Triggers\", \"Advanced Analytics & Exports\", \"Priority Email Support\"]',1,3,'2026-10-09 12:52:45','2026-10-09 12:52:45'),(4,'Enterprise','enterprise','Unlimited scale, custom security, and dedicated API capacity',7999.00,799900,'monthly',-1,100000,-1,1024,'[\"Unlimited AI Agents\", \"100,000 AI Messages/month\", \"Unlimited Team Members\", \"1 GB Knowledge Base Storage\", \"Custom Integrations & REST API\", \"Business Hours Routing\", \"24/7 Priority SLA Support\"]',1,4,'2026-10-09 12:52:45','2026-10-09 12:52:45');
/*!40000 ALTER TABLE `plans` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `role_permissions`
--

DROP TABLE IF EXISTS `role_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_permissions` (
  `role_id` bigint unsigned NOT NULL,
  `permission_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`role_id`,`permission_id`),
  KEY `fk_role_permissions_permission` (`permission_id`),
  CONSTRAINT `fk_role_permissions_permission` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_role_permissions_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `role_permissions`
--

LOCK TABLES `role_permissions` WRITE;
/*!40000 ALTER TABLE `role_permissions` DISABLE KEYS */;
INSERT INTO `role_permissions` VALUES (1,1,'2026-09-25 07:32:43'),(1,2,'2026-09-25 07:32:43'),(1,3,'2026-09-25 07:32:43'),(1,4,'2026-09-25 07:32:43'),(1,5,'2026-09-25 07:32:43'),(1,6,'2026-09-25 07:32:43'),(1,7,'2026-09-25 07:32:43'),(1,8,'2026-09-25 07:32:43'),(1,9,'2026-09-25 07:32:43'),(1,10,'2026-09-25 07:32:43'),(1,11,'2026-09-25 07:32:43'),(1,12,'2026-09-25 07:32:43'),(1,13,'2026-09-25 07:32:43'),(1,14,'2026-09-25 07:32:43'),(1,15,'2026-09-25 07:32:43'),(1,16,'2026-09-25 07:32:43'),(1,17,'2026-09-25 07:32:43'),(1,18,'2026-09-25 07:32:43'),(1,19,'2026-09-25 07:32:43'),(1,20,'2026-09-25 07:32:43'),(1,21,'2026-09-25 07:32:43'),(1,22,'2026-09-25 07:32:43'),(1,23,'2026-09-25 07:32:43'),(1,24,'2026-09-25 07:32:43'),(1,25,'2026-10-09 06:41:21'),(1,26,'2026-10-09 06:41:21'),(1,27,'2026-10-09 09:08:43'),(1,28,'2026-10-09 09:08:43'),(1,29,'2026-10-09 10:12:27'),(2,1,'2026-09-25 07:32:43'),(2,2,'2026-09-25 07:32:43'),(2,3,'2026-09-25 07:32:43'),(2,4,'2026-09-25 07:32:43'),(2,5,'2026-09-25 07:32:43'),(2,6,'2026-09-25 07:32:43'),(2,7,'2026-09-25 07:32:43'),(2,8,'2026-09-25 07:32:43'),(2,9,'2026-09-25 07:32:43'),(2,10,'2026-09-25 07:32:43'),(2,11,'2026-09-25 07:32:43'),(2,12,'2026-09-25 07:32:43'),(2,13,'2026-09-25 07:32:43'),(2,14,'2026-09-25 07:32:43'),(2,15,'2026-09-25 07:32:43'),(2,16,'2026-09-25 07:32:43'),(2,17,'2026-09-25 07:32:43'),(2,18,'2026-09-25 07:32:43'),(2,19,'2026-09-25 07:32:43'),(2,20,'2026-09-25 07:32:43'),(2,21,'2026-09-25 07:32:43'),(2,23,'2026-09-25 07:32:43'),(2,24,'2026-09-25 07:32:43'),(2,25,'2026-10-09 06:41:21'),(2,26,'2026-10-09 06:41:21'),(2,27,'2026-10-09 09:08:43'),(2,28,'2026-10-09 09:08:43'),(2,29,'2026-10-09 10:12:27'),(3,1,'2026-09-25 07:32:43'),(3,2,'2026-09-25 07:32:43'),(3,3,'2026-09-25 07:32:43'),(3,4,'2026-09-25 07:32:43'),(3,6,'2026-09-25 07:32:43'),(3,7,'2026-09-25 07:32:43'),(3,8,'2026-09-25 07:32:43'),(3,10,'2026-09-25 07:32:43'),(3,11,'2026-09-25 07:32:43'),(3,12,'2026-09-25 07:32:43'),(3,13,'2026-09-25 07:32:43'),(3,14,'2026-09-25 07:32:43'),(3,18,'2026-09-25 07:32:43'),(3,19,'2026-09-25 07:32:43'),(3,20,'2026-10-09 07:40:39'),(3,25,'2026-10-09 06:41:21'),(3,26,'2026-10-09 06:41:21'),(3,27,'2026-10-09 09:08:43'),(3,28,'2026-10-09 09:08:43'),(3,29,'2026-10-09 10:12:27'),(4,1,'2026-09-25 07:32:43'),(4,10,'2026-09-25 07:32:43'),(4,11,'2026-09-25 07:32:43'),(4,12,'2026-09-25 07:32:43'),(4,13,'2026-09-25 07:32:43'),(4,14,'2026-09-25 07:32:43'),(4,19,'2026-10-09 07:47:21'),(4,25,'2026-10-09 06:41:21'),(4,27,'2026-10-09 09:08:43'),(5,1,'2026-09-25 07:32:43'),(5,2,'2026-09-25 07:32:43'),(5,6,'2026-09-25 07:32:43'),(5,10,'2026-09-25 07:32:43'),(5,12,'2026-09-25 07:32:43'),(5,18,'2026-09-25 07:32:43'),(5,19,'2026-10-09 07:47:21'),(5,25,'2026-10-09 06:41:21'),(5,27,'2026-10-09 09:08:43'),(5,29,'2026-10-09 10:12:27');
/*!40000 ALTER TABLE `role_permissions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `roles`
--

DROP TABLE IF EXISTS `roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `roles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `roles`
--

LOCK TABLES `roles` WRITE;
/*!40000 ALTER TABLE `roles` DISABLE KEYS */;
INSERT INTO `roles` VALUES (1,'Owner','Full control of the organization','2026-09-25 07:32:42'),(2,'Admin','Administrative control of the organization','2026-09-25 07:32:42'),(3,'Manager','Manage operational resources','2026-09-25 07:32:42'),(4,'Agent','Handle conversations and leads','2026-09-25 07:32:42'),(5,'Viewer','Read-only access','2026-09-25 07:32:42');
/*!40000 ALTER TABLE `roles` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `tenant_api_tokens`
--

DROP TABLE IF EXISTS `tenant_api_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tenant_api_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_prefix` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scopes` json NOT NULL,
  `status` enum('active','revoked') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `last_used_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `fk_tenant_api_tokens_user` (`created_by`),
  KEY `idx_tokens_org` (`organization_id`,`status`),
  KEY `idx_tokens_hash` (`token_hash`,`status`),
  CONSTRAINT `fk_tenant_api_tokens_org` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tenant_api_tokens_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `tenant_api_tokens`
--

LOCK TABLES `tenant_api_tokens` WRITE;
/*!40000 ALTER TABLE `tenant_api_tokens` DISABLE KEYS */;
INSERT INTO `tenant_api_tokens` VALUES (1,1,'Backend Data Pipeline','sk_live_2a964a...c421','23a32204ae6cb9bbec17913329533130b644a72066c8a499917df2a7066d0d74','[\"conversations.read\", \"leads.read\", \"contacts.read\", \"contacts.write\"]','active','2026-10-09 07:46:35',NULL,1,'2026-10-09 07:46:34','2026-10-09 07:46:35'),(2,1,'Backend Data Pipeline','sk_live_e54ab0...6c10','863cf057f565b355c690069f645512a1acbd7c8e26deab9d7992737375047939','[\"conversations.read\", \"leads.read\", \"contacts.read\", \"contacts.write\"]','active','2026-10-09 07:48:08',NULL,1,'2026-10-09 07:48:07','2026-10-09 07:48:08'),(3,1,'Backend Data Pipeline','sk_live_49da70...f9d7','b586242e1e0d6fc523af6776f45b170035bcb8371532d94f5596687194a5a642','[\"conversations.read\", \"leads.read\", \"contacts.read\", \"contacts.write\"]','active','2026-10-09 07:48:49',NULL,1,'2026-10-09 07:48:47','2026-10-09 07:48:49'),(4,1,'backend','sk_live_29ea9f...e3ab','a0b20426aff5851eb6e21678e2fccd9241eb43e3b71a0f715fc44636d9eb781b','[\"conversations.read\", \"leads.read\", \"contacts.read\"]','active',NULL,NULL,1,'2026-10-09 08:59:11','2026-10-09 08:59:11');
/*!40000 ALTER TABLE `tenant_api_tokens` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `usage_logs`
--

DROP TABLE IF EXISTS `usage_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `usage_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `bot_id` bigint unsigned DEFAULT NULL,
  `conversation_id` bigint unsigned DEFAULT NULL,
  `model` varchar(255) DEFAULT NULL,
  `prompt_tokens` int DEFAULT NULL,
  `completion_tokens` int DEFAULT NULL,
  `response_time_ms` int DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_usage_bot_created` (`bot_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `usage_logs`
--

LOCK TABLES `usage_logs` WRITE;
/*!40000 ALTER TABLE `usage_logs` DISABLE KEYS */;
/*!40000 ALTER TABLE `usage_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `status` enum('active','inactive','invited') NOT NULL DEFAULT 'active',
  `last_login_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_users_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES (1,'Tarun Owner','taruun93@gmail.com','$2y$10$ODZTrR2IBia4lOa2SwUCFuyi6mFxDvMj1L/.wfLSfcpSpGxpjGnua','active','2026-10-12 06:17:00','2026-09-25 07:52:25','2026-10-12 06:17:00'),(2,'Acme Admin','acme_admin@example.com','$2y$10$blhgS7EcuhzItups9idi6.t04TNNqg8GVmpEA6qRkcAVKK1ogR/Ti','active','2026-10-10 11:33:09','2026-10-09 06:00:03','2026-10-10 11:33:09'),(3,'Viewer User','viewer@example.com','$2y$10$7EFCG.foH3t9HRc3JyVAhuxLFo3bnSDwbHZKFdo4UG2OGQjMPADnO','active','2026-10-10 11:33:09','2026-10-09 06:03:17','2026-10-10 11:33:09'),(4,'Sarah Connor','colleague.1791547375164@example.test','$2y$10$beza4xdLNMktmjIrim/FmeRGoVoLcBybPG/ukE4rXyKgFgAIyQqD.','active','2026-10-09 12:02:55','2026-10-09 12:02:55','2026-10-09 12:02:55'),(5,'Sarah Connor','colleague.1791547708436@example.test','$2y$10$UrqhRneyWUTYqUd7KcAoee/3TY3FQbnQn5kxcysKrYoGBg/Pnpe6C','active','2026-10-09 12:08:28','2026-10-09 12:08:28','2026-10-09 12:08:29'),(6,'Sarah Connor','colleague.1791547734441@example.test','$2y$10$uGDmvelfry0phfpAor20NOjxL1yBySrcOQP8rqCLnMXhst8FuOOYa','active','2026-10-09 12:08:54','2026-10-09 12:08:54','2026-10-09 12:08:54'),(7,'starff','acme.staff.1791547735134@example.test','$2y$10$g2rduRx5JOPbH7poMLHIi.HDYFRjfQRXPbB2ZpeflgBGnlNSBjBAa','active','2026-10-10 07:59:13','2026-10-10 07:58:29','2026-10-10 07:59:13'),(8,'Sarah Connor','colleague.1791624168016@example.test','$2y$10$h9Q/YLdfO/re9jjouzjE7OlCyIStiKVKEpOdk7aTlMXdZTF2/Vr2G','active','2026-10-10 09:22:48','2026-10-10 09:22:48','2026-10-10 09:22:48'),(9,'Sarah Connor','colleague.1791626065484@example.test','$2y$10$v0FVtFuL5F44SYS.tvLw8eN99Jiu4EPS.0xhqrdNFTEnCOeHSYc0u','active','2026-10-10 09:54:25','2026-10-10 09:54:25','2026-10-10 09:54:26'),(10,'Sarah Connor','colleague.1791631535025@example.test','$2y$10$MY10UV8kuZkiuO9JdY2cuOKOPC2/sNZTV6mMS3rwYSIISQ/7zvqZm','active','2026-10-10 11:25:35','2026-10-10 11:25:35','2026-10-10 11:25:35');
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `webhook_deliveries`
--

DROP TABLE IF EXISTS `webhook_deliveries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `webhook_deliveries` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `webhook_id` bigint unsigned NOT NULL,
  `organization_id` bigint unsigned NOT NULL,
  `event_type` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `event_id` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` json NOT NULL,
  `response_code` int DEFAULT NULL,
  `response_body` text COLLATE utf8mb4_unicode_ci,
  `error_message` text COLLATE utf8mb4_unicode_ci,
  `duration_ms` int DEFAULT NULL,
  `status` enum('success','failed','pending') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `delivered_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_webhook_deliveries_webhook` (`webhook_id`,`delivered_at`),
  KEY `idx_webhook_deliveries_org` (`organization_id`,`delivered_at`),
  KEY `idx_webhook_deliveries_status` (`status`),
  CONSTRAINT `fk_webhook_deliveries_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_webhook_deliveries_webhook` FOREIGN KEY (`webhook_id`) REFERENCES `webhooks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=66 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `webhook_deliveries`
--

LOCK TABLES `webhook_deliveries` WRITE;
/*!40000 ALTER TABLE `webhook_deliveries` DISABLE KEYS */;
INSERT INTO `webhook_deliveries` VALUES (1,1,1,'webhook.test','evt_c5877d9d391d8d267cd24ed3885501b7','{\"id\": \"evt_c5877d9d391d8d267cd24ed3885501b7\", \"data\": {\"timestamp\": 1791531992, \"webhook_id\": 1, \"sample_lead\": {\"id\": 9999, \"name\": \"Alex Morgan\", \"email\": \"alex.morgan@example.com\", \"phone\": \"+1 (555) 019-2834\", \"score\": 85, \"source\": \"website_widget\", \"status\": \"new\"}, \"test_message\": \"This is a test webhook delivery from your AI Chatbot SaaS platform.\", \"webhook_name\": \"Production Lead Webhook\", \"organization_id\": 1}, \"event\": \"webhook.test\", \"timestamp\": 1791531992, \"created_at\": \"2026-10-09T07:46:32Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',1718,'failed','2026-10-09 07:46:34'),(2,1,1,'contact.created','evt_6302275887b4496d2a1d02bc8c80f1e0','{\"id\": \"evt_6302275887b4496d2a1d02bc8c80f1e0\", \"data\": {\"name\": \"API Partner Lead\", \"email\": \"api_contact_1791531994681@example.com\", \"phone\": \"+1 555 987 6543\", \"source\": \"rest_api\", \"contact_id\": 12, \"created_at\": \"2026-10-09T07:46:34Z\"}, \"event\": \"contact.created\", \"timestamp\": 1791531994, \"created_at\": \"2026-10-09T07:46:34Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',497,'failed','2026-10-09 07:46:35'),(3,1,1,'lead.created','evt_cc1f479c7b32152110044ea296f92b41','{\"id\": \"evt_cc1f479c7b32152110044ea296f92b41\", \"data\": {\"name\": \"Webhook Event Verified Lead\", \"email\": \"webhook_lead_1791531995617@example.com\", \"phone\": \"+1 555 432 1098\", \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 13, \"contact_id\": 13, \"created_at\": \"2026-10-09T07:46:35Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791531995, \"created_at\": \"2026-10-09T07:46:35Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',463,'failed','2026-10-09 07:46:36'),(4,2,1,'webhook.test','evt_a01ddaaeae0bd4761a80896c21eeb100','{\"id\": \"evt_a01ddaaeae0bd4761a80896c21eeb100\", \"data\": {\"timestamp\": 1791532086, \"webhook_id\": 2, \"sample_lead\": {\"id\": 9999, \"name\": \"Alex Morgan\", \"email\": \"alex.morgan@example.com\", \"phone\": \"+1 (555) 019-2834\", \"score\": 85, \"source\": \"website_widget\", \"status\": \"new\"}, \"test_message\": \"This is a test webhook delivery from your AI Chatbot SaaS platform.\", \"webhook_name\": \"Production Lead Webhook\", \"organization_id\": 1}, \"event\": \"webhook.test\", \"timestamp\": 1791532086, \"created_at\": \"2026-10-09T07:48:06Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',473,'failed','2026-10-09 07:48:07'),(5,1,1,'contact.created','evt_ac38f40c37c1ca22b80ed7e60bb88b75','{\"id\": \"evt_ac38f40c37c1ca22b80ed7e60bb88b75\", \"data\": {\"name\": \"API Partner Lead\", \"email\": \"api_contact_1791532087577@example.com\", \"phone\": \"+1 555 987 6543\", \"source\": \"rest_api\", \"contact_id\": 12, \"created_at\": \"2026-10-09T07:48:07Z\"}, \"event\": \"contact.created\", \"timestamp\": 1791532087, \"created_at\": \"2026-10-09T07:48:07Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',503,'failed','2026-10-09 07:48:08'),(6,2,1,'contact.created','evt_f4fa0a82b179ab674fb14f508c3cb9b5','{\"id\": \"evt_f4fa0a82b179ab674fb14f508c3cb9b5\", \"data\": {\"name\": \"API Partner Lead\", \"email\": \"api_contact_1791532087577@example.com\", \"phone\": \"+1 555 987 6543\", \"source\": \"rest_api\", \"contact_id\": 12, \"created_at\": \"2026-10-09T07:48:07Z\"}, \"event\": \"contact.created\", \"timestamp\": 1791532088, \"created_at\": \"2026-10-09T07:48:08Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',511,'failed','2026-10-09 07:48:08'),(7,1,1,'lead.created','evt_f2643fece461e54e90e431f0f9a3cc9d','{\"id\": \"evt_f2643fece461e54e90e431f0f9a3cc9d\", \"data\": {\"name\": \"Webhook Event Verified Lead\", \"email\": \"webhook_lead_1791532089107@example.com\", \"phone\": \"+1 555 432 1098\", \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 14, \"contact_id\": 13, \"created_at\": \"2026-10-09T07:48:09Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791532089, \"created_at\": \"2026-10-09T07:48:09Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',1039,'failed','2026-10-09 07:48:10'),(8,2,1,'lead.created','evt_239a3b31f3ef1dd652ff09025c1e948a','{\"id\": \"evt_239a3b31f3ef1dd652ff09025c1e948a\", \"data\": {\"name\": \"Webhook Event Verified Lead\", \"email\": \"webhook_lead_1791532089107@example.com\", \"phone\": \"+1 555 432 1098\", \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 14, \"contact_id\": 13, \"created_at\": \"2026-10-09T07:48:09Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791532090, \"created_at\": \"2026-10-09T07:48:10Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',451,'failed','2026-10-09 07:48:10'),(9,3,1,'webhook.test','evt_b0727d5d47f6d6d1086f63bb88d449b6','{\"id\": \"evt_b0727d5d47f6d6d1086f63bb88d449b6\", \"data\": {\"timestamp\": 1791532126, \"webhook_id\": 3, \"sample_lead\": {\"id\": 9999, \"name\": \"Alex Morgan\", \"email\": \"alex.morgan@example.com\", \"phone\": \"+1 (555) 019-2834\", \"score\": 85, \"source\": \"website_widget\", \"status\": \"new\"}, \"test_message\": \"This is a test webhook delivery from your AI Chatbot SaaS platform.\", \"webhook_name\": \"Production Lead Webhook\", \"organization_id\": 1}, \"event\": \"webhook.test\", \"timestamp\": 1791532126, \"created_at\": \"2026-10-09T07:48:46Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',478,'failed','2026-10-09 07:48:47'),(10,1,1,'contact.created','evt_6a185bbd6519bc473b1af4d7b4cf7a17','{\"id\": \"evt_6a185bbd6519bc473b1af4d7b4cf7a17\", \"data\": {\"name\": \"API Partner Lead\", \"email\": \"api_contact_1791532127795@example.com\", \"phone\": \"+1 555 987 6543\", \"source\": \"rest_api\", \"contact_id\": 12, \"created_at\": \"2026-10-09T07:48:47Z\"}, \"event\": \"contact.created\", \"timestamp\": 1791532127, \"created_at\": \"2026-10-09T07:48:47Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',514,'failed','2026-10-09 07:48:48'),(11,2,1,'contact.created','evt_e7d5bd56cc163c85aea44a3423f8018e','{\"id\": \"evt_e7d5bd56cc163c85aea44a3423f8018e\", \"data\": {\"name\": \"API Partner Lead\", \"email\": \"api_contact_1791532127795@example.com\", \"phone\": \"+1 555 987 6543\", \"source\": \"rest_api\", \"contact_id\": 12, \"created_at\": \"2026-10-09T07:48:47Z\"}, \"event\": \"contact.created\", \"timestamp\": 1791532128, \"created_at\": \"2026-10-09T07:48:48Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',477,'failed','2026-10-09 07:48:48'),(12,3,1,'contact.created','evt_de07bfcb49f40e06b33adcf8d78f81b9','{\"id\": \"evt_de07bfcb49f40e06b33adcf8d78f81b9\", \"data\": {\"name\": \"API Partner Lead\", \"email\": \"api_contact_1791532127795@example.com\", \"phone\": \"+1 555 987 6543\", \"source\": \"rest_api\", \"contact_id\": 12, \"created_at\": \"2026-10-09T07:48:47Z\"}, \"event\": \"contact.created\", \"timestamp\": 1791532128, \"created_at\": \"2026-10-09T07:48:48Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',478,'failed','2026-10-09 07:48:49'),(13,1,1,'lead.created','evt_1aa101de5875864216b450f393955ed5','{\"id\": \"evt_1aa101de5875864216b450f393955ed5\", \"data\": {\"name\": \"Webhook Event Verified Lead\", \"email\": \"webhook_lead_1791532129687@example.com\", \"phone\": \"+1 555 432 1098\", \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 15, \"contact_id\": 13, \"created_at\": \"2026-10-09T07:48:49Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791532129, \"created_at\": \"2026-10-09T07:48:49Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',445,'failed','2026-10-09 07:48:50'),(14,2,1,'lead.created','evt_7963305a872be9c1d0ccc99e5e291af7','{\"id\": \"evt_7963305a872be9c1d0ccc99e5e291af7\", \"data\": {\"name\": \"Webhook Event Verified Lead\", \"email\": \"webhook_lead_1791532129687@example.com\", \"phone\": \"+1 555 432 1098\", \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 15, \"contact_id\": 13, \"created_at\": \"2026-10-09T07:48:49Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791532130, \"created_at\": \"2026-10-09T07:48:50Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',447,'failed','2026-10-09 07:48:50'),(15,3,1,'lead.created','evt_af64ea93dc2c6a808f71954acbaad3f4','{\"id\": \"evt_af64ea93dc2c6a808f71954acbaad3f4\", \"data\": {\"name\": \"Webhook Event Verified Lead\", \"email\": \"webhook_lead_1791532129687@example.com\", \"phone\": \"+1 555 432 1098\", \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 15, \"contact_id\": 13, \"created_at\": \"2026-10-09T07:48:49Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791532130, \"created_at\": \"2026-10-09T07:48:50Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',504,'failed','2026-10-09 07:48:51'),(16,3,1,'webhook.test','evt_e85a1f434bc06f57ba42723bac58488a','{\"id\": \"evt_e85a1f434bc06f57ba42723bac58488a\", \"data\": {\"timestamp\": 1791532275, \"webhook_id\": 3, \"sample_lead\": {\"id\": 9999, \"name\": \"Alex Morgan\", \"email\": \"alex.morgan@example.com\", \"phone\": \"+1 (555) 019-2834\", \"score\": 85, \"source\": \"website_widget\", \"status\": \"new\"}, \"test_message\": \"This is a test webhook delivery from your AI Chatbot SaaS platform.\", \"webhook_name\": \"Production Lead Webhook\", \"organization_id\": 1}, \"event\": \"webhook.test\", \"timestamp\": 1791532275, \"created_at\": \"2026-10-09T07:51:15Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',525,'failed','2026-10-09 07:51:15'),(17,3,1,'webhook.test','evt_b741421ce6ce1452a354a6d276fa9475','{\"id\": \"evt_b741421ce6ce1452a354a6d276fa9475\", \"data\": {\"timestamp\": 1791536282, \"webhook_id\": 3, \"sample_lead\": {\"id\": 9999, \"name\": \"Alex Morgan\", \"email\": \"alex.morgan@example.com\", \"phone\": \"+1 (555) 019-2834\", \"score\": 85, \"source\": \"website_widget\", \"status\": \"new\"}, \"test_message\": \"This is a test webhook delivery from your AI Chatbot SaaS platform.\", \"webhook_name\": \"Production Lead Webhook\", \"organization_id\": 1}, \"event\": \"webhook.test\", \"timestamp\": 1791536282, \"created_at\": \"2026-10-09T08:58:02Z\", \"organization_id\": 1}',405,'','HTTP response code 405',588,'failed','2026-10-09 08:58:02'),(18,3,1,'webhook.test','evt_413f66d3056182d4a24e84e759274a45','{\"id\": \"evt_413f66d3056182d4a24e84e759274a45\", \"data\": {\"timestamp\": 1791536307, \"webhook_id\": 3, \"sample_lead\": {\"id\": 9999, \"name\": \"Alex Morgan\", \"email\": \"alex.morgan@example.com\", \"phone\": \"+1 (555) 019-2834\", \"score\": 85, \"source\": \"website_widget\", \"status\": \"new\"}, \"test_message\": \"This is a test webhook delivery from your AI Chatbot SaaS platform.\", \"webhook_name\": \"Production Lead Webhook\", \"organization_id\": 1}, \"event\": \"webhook.test\", \"timestamp\": 1791536307, \"created_at\": \"2026-10-09T08:58:27Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',528,'failed','2026-10-09 08:58:28'),(21,1,1,'lead.created','evt_45c2f45c3d5654debf83582e2cb043e9','{\"id\": \"evt_45c2f45c3d5654debf83582e2cb043e9\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 16, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:25:17Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537917, \"created_at\": \"2026-10-09T09:25:17Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',626,'failed','2026-10-09 09:25:18'),(22,2,1,'lead.created','evt_0dad4932da505fecd76d9519902a2dcf','{\"id\": \"evt_0dad4932da505fecd76d9519902a2dcf\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 16, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:25:17Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537918, \"created_at\": \"2026-10-09T09:25:18Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',505,'failed','2026-10-09 09:25:19'),(23,3,1,'lead.created','evt_6d0be0b9e986016b7fa56c65724bef71','{\"id\": \"evt_6d0be0b9e986016b7fa56c65724bef71\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 16, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:25:17Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537919, \"created_at\": \"2026-10-09T09:25:19Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',563,'failed','2026-10-09 09:25:19'),(24,1,1,'contact.created','evt_32ab964f25061fb8d6ec86dcbc438c1f','{\"id\": \"evt_32ab964f25061fb8d6ec86dcbc438c1f\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": null, \"source\": \"widget\", \"contact_id\": 14, \"created_at\": \"2026-10-09T09:25:20Z\"}, \"event\": \"contact.created\", \"timestamp\": 1791537920, \"created_at\": \"2026-10-09T09:25:20Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',600,'failed','2026-10-09 09:25:21'),(25,2,1,'contact.created','evt_dd3d4626b9110ec95ce9d5e68e352dbc','{\"id\": \"evt_dd3d4626b9110ec95ce9d5e68e352dbc\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": null, \"source\": \"widget\", \"contact_id\": 14, \"created_at\": \"2026-10-09T09:25:20Z\"}, \"event\": \"contact.created\", \"timestamp\": 1791537921, \"created_at\": \"2026-10-09T09:25:21Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',571,'failed','2026-10-09 09:25:22'),(26,3,1,'contact.created','evt_b61b57e71e45e228b9bde4465c54c5b3','{\"id\": \"evt_b61b57e71e45e228b9bde4465c54c5b3\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": null, \"source\": \"widget\", \"contact_id\": 14, \"created_at\": \"2026-10-09T09:25:20Z\"}, \"event\": \"contact.created\", \"timestamp\": 1791537922, \"created_at\": \"2026-10-09T09:25:22Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',517,'failed','2026-10-09 09:25:22'),(27,1,1,'lead.created','evt_d387c4337d151bb702567cc481e2a68a','{\"id\": \"evt_d387c4337d151bb702567cc481e2a68a\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 17, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:25:22Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537922, \"created_at\": \"2026-10-09T09:25:22Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',485,'failed','2026-10-09 09:25:23'),(28,2,1,'lead.created','evt_186853c7185eb07db6392d52bd0e0e1d','{\"id\": \"evt_186853c7185eb07db6392d52bd0e0e1d\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 17, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:25:22Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537923, \"created_at\": \"2026-10-09T09:25:23Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',502,'failed','2026-10-09 09:25:23'),(29,3,1,'lead.created','evt_19011b523e7cfc5ce5cc453f038eba9b','{\"id\": \"evt_19011b523e7cfc5ce5cc453f038eba9b\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 17, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:25:22Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537923, \"created_at\": \"2026-10-09T09:25:23Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',520,'failed','2026-10-09 09:25:24'),(30,1,1,'lead.created','evt_12ea823a955f57fb275cf8b379e58b0d','{\"id\": \"evt_12ea823a955f57fb275cf8b379e58b0d\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 18, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:26:35Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537995, \"created_at\": \"2026-10-09T09:26:35Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',740,'failed','2026-10-09 09:26:35'),(31,2,1,'lead.created','evt_ec1536d443a8135194e716c5430f8564','{\"id\": \"evt_ec1536d443a8135194e716c5430f8564\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 18, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:26:35Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537995, \"created_at\": \"2026-10-09T09:26:35Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',496,'failed','2026-10-09 09:26:36'),(32,3,1,'lead.created','evt_a5d52edd209ef327326a533ab7a27589','{\"id\": \"evt_a5d52edd209ef327326a533ab7a27589\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 18, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:26:35Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537996, \"created_at\": \"2026-10-09T09:26:36Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',551,'failed','2026-10-09 09:26:37'),(33,1,1,'lead.created','evt_7bcffa9f9072363c2854a08906d7d3aa','{\"id\": \"evt_7bcffa9f9072363c2854a08906d7d3aa\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 19, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:26:38Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537998, \"created_at\": \"2026-10-09T09:26:38Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',500,'failed','2026-10-09 09:26:38'),(34,2,1,'lead.created','evt_15405a24839584ccb33307589996d7d3','{\"id\": \"evt_15405a24839584ccb33307589996d7d3\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 19, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:26:38Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537998, \"created_at\": \"2026-10-09T09:26:38Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',502,'failed','2026-10-09 09:26:39'),(35,3,1,'lead.created','evt_d33149298dc7e005e0b697f311bb99ba','{\"id\": \"evt_d33149298dc7e005e0b697f311bb99ba\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 19, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:26:38Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791537999, \"created_at\": \"2026-10-09T09:26:39Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',700,'failed','2026-10-09 09:26:39'),(36,1,1,'lead.created','evt_52e8a6d16dd6abeb5f0eedaf4c7ada60','{\"id\": \"evt_52e8a6d16dd6abeb5f0eedaf4c7ada60\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 20, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:27:44Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791538064, \"created_at\": \"2026-10-09T09:27:44Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',690,'failed','2026-10-09 09:27:45'),(37,2,1,'lead.created','evt_05f366b52710d7d74d3b84bfbb05b4b7','{\"id\": \"evt_05f366b52710d7d74d3b84bfbb05b4b7\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 20, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:27:44Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791538065, \"created_at\": \"2026-10-09T09:27:45Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',512,'failed','2026-10-09 09:27:45'),(38,3,1,'lead.created','evt_9a3d7a3d1229f78afd2dd8b88e7474be','{\"id\": \"evt_9a3d7a3d1229f78afd2dd8b88e7474be\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 20, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:27:44Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791538065, \"created_at\": \"2026-10-09T09:27:45Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',570,'failed','2026-10-09 09:27:46'),(39,1,1,'lead.created','evt_bdc20ee1a371d874be5d88c53a1a154b','{\"id\": \"evt_bdc20ee1a371d874be5d88c53a1a154b\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 21, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:27:47Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791538067, \"created_at\": \"2026-10-09T09:27:47Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',502,'failed','2026-10-09 09:27:48'),(40,2,1,'lead.created','evt_cb20b63854cf3f2f3fad91ee8310a2c9','{\"id\": \"evt_cb20b63854cf3f2f3fad91ee8310a2c9\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 21, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:27:47Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791538068, \"created_at\": \"2026-10-09T09:27:48Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',518,'failed','2026-10-09 09:27:49'),(41,3,1,'lead.created','evt_a13d32de3c60872249acd325eb7c7715','{\"id\": \"evt_a13d32de3c60872249acd325eb7c7715\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 21, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:27:47Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791538069, \"created_at\": \"2026-10-09T09:27:49Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',511,'failed','2026-10-09 09:27:49'),(42,1,1,'lead.created','evt_dbe38e7ff42f372c367ba89639661fb3','{\"id\": \"evt_dbe38e7ff42f372c367ba89639661fb3\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 22, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:46:39Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791539199, \"created_at\": \"2026-10-09T09:46:39Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',662,'failed','2026-10-09 09:46:40'),(43,2,1,'lead.created','evt_474149d2aa0f0bf97eb6f690c175f287','{\"id\": \"evt_474149d2aa0f0bf97eb6f690c175f287\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 22, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:46:39Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791539200, \"created_at\": \"2026-10-09T09:46:40Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',472,'failed','2026-10-09 09:46:41'),(44,3,1,'lead.created','evt_5f3031a8a8b9272067e640d8871de464','{\"id\": \"evt_5f3031a8a8b9272067e640d8871de464\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 22, \"contact_id\": 11, \"created_at\": \"2026-10-09T09:46:39Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791539201, \"created_at\": \"2026-10-09T09:46:41Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',473,'failed','2026-10-09 09:46:41'),(45,1,1,'lead.created','evt_ab5117c29488ce7daea7fc949dad05dc','{\"id\": \"evt_ab5117c29488ce7daea7fc949dad05dc\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 23, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:46:42Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791539202, \"created_at\": \"2026-10-09T09:46:42Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',536,'failed','2026-10-09 09:46:43'),(46,2,1,'lead.created','evt_fc3f57c7d8fe27bd3438b9a00c6e33cd','{\"id\": \"evt_fc3f57c7d8fe27bd3438b9a00c6e33cd\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 23, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:46:42Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791539203, \"created_at\": \"2026-10-09T09:46:43Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',561,'failed','2026-10-09 09:46:43'),(47,3,1,'lead.created','evt_8242d74a5c35271d83edc565e4c796f9','{\"id\": \"evt_8242d74a5c35271d83edc565e4c796f9\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 23, \"contact_id\": 14, \"created_at\": \"2026-10-09T09:46:42Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791539203, \"created_at\": \"2026-10-09T09:46:43Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',590,'failed','2026-10-09 09:46:44'),(48,1,1,'lead.created','evt_6200b3e7bc69df829c95224f48bd108d','{\"id\": \"evt_6200b3e7bc69df829c95224f48bd108d\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 24, \"contact_id\": 11, \"created_at\": \"2026-10-09T10:23:29Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791541409, \"created_at\": \"2026-10-09T10:23:29Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',602,'failed','2026-10-09 10:23:30'),(49,2,1,'lead.created','evt_8ddd5e708170c9713a48b6c7fea4300a','{\"id\": \"evt_8ddd5e708170c9713a48b6c7fea4300a\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 24, \"contact_id\": 11, \"created_at\": \"2026-10-09T10:23:29Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791541410, \"created_at\": \"2026-10-09T10:23:30Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',524,'failed','2026-10-09 10:23:31'),(50,3,1,'lead.created','evt_c15d2ef6c84d47be7fa38b91e667b2eb','{\"id\": \"evt_c15d2ef6c84d47be7fa38b91e667b2eb\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 24, \"contact_id\": 11, \"created_at\": \"2026-10-09T10:23:29Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791541411, \"created_at\": \"2026-10-09T10:23:31Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',511,'failed','2026-10-09 10:23:31'),(51,1,1,'lead.created','evt_2fdbb157148420b7846277ffd5b4c830','{\"id\": \"evt_2fdbb157148420b7846277ffd5b4c830\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 25, \"contact_id\": 14, \"created_at\": \"2026-10-09T10:23:33Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791541413, \"created_at\": \"2026-10-09T10:23:33Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',677,'failed','2026-10-09 10:23:34'),(52,2,1,'lead.created','evt_7455157162e3e8a8442bdd61ffaa3c0b','{\"id\": \"evt_7455157162e3e8a8442bdd61ffaa3c0b\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 25, \"contact_id\": 14, \"created_at\": \"2026-10-09T10:23:33Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791541415, \"created_at\": \"2026-10-09T10:23:35Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',517,'failed','2026-10-09 10:23:35'),(53,3,1,'lead.created','evt_cf66584dfacaa7c6e58e0aeefa2b94b0','{\"id\": \"evt_cf66584dfacaa7c6e58e0aeefa2b94b0\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 25, \"contact_id\": 14, \"created_at\": \"2026-10-09T10:23:33Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791541415, \"created_at\": \"2026-10-09T10:23:35Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',550,'failed','2026-10-09 10:23:36'),(54,1,1,'lead.created','evt_73ff802d4643ff662898cb184ef11910','{\"id\": \"evt_73ff802d4643ff662898cb184ef11910\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 26, \"contact_id\": 11, \"created_at\": \"2026-10-09T10:55:43Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791543343, \"created_at\": \"2026-10-09T10:55:43Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',651,'failed','2026-10-09 10:55:43'),(55,2,1,'lead.created','evt_de8ed2d9f3adde9bb60a8b7df50bd35c','{\"id\": \"evt_de8ed2d9f3adde9bb60a8b7df50bd35c\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 26, \"contact_id\": 11, \"created_at\": \"2026-10-09T10:55:43Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791543343, \"created_at\": \"2026-10-09T10:55:43Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',531,'failed','2026-10-09 10:55:44'),(56,3,1,'lead.created','evt_b24b12413bb0b624452f4ce2c76619f2','{\"id\": \"evt_b24b12413bb0b624452f4ce2c76619f2\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 26, \"contact_id\": 11, \"created_at\": \"2026-10-09T10:55:43Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791543344, \"created_at\": \"2026-10-09T10:55:44Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',478,'failed','2026-10-09 10:55:44'),(57,1,1,'lead.created','evt_6dc2879d1a0c1da1c4197397e5d5c2ec','{\"id\": \"evt_6dc2879d1a0c1da1c4197397e5d5c2ec\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 27, \"contact_id\": 14, \"created_at\": \"2026-10-09T10:55:45Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791543345, \"created_at\": \"2026-10-09T10:55:45Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',509,'failed','2026-10-09 10:55:46'),(58,2,1,'lead.created','evt_9bdfab7f54ab2d8f50fd88b16ab34965','{\"id\": \"evt_9bdfab7f54ab2d8f50fd88b16ab34965\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 27, \"contact_id\": 14, \"created_at\": \"2026-10-09T10:55:45Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791543346, \"created_at\": \"2026-10-09T10:55:46Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',513,'failed','2026-10-09 10:55:46'),(59,3,1,'lead.created','evt_1ae28507bd6c7e1e625d6f62a6ce4c00','{\"id\": \"evt_1ae28507bd6c7e1e625d6f62a6ce4c00\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 27, \"contact_id\": 14, \"created_at\": \"2026-10-09T10:55:45Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791543346, \"created_at\": \"2026-10-09T10:55:46Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',558,'failed','2026-10-09 10:55:47'),(60,1,1,'lead.created','evt_4eb1f6f0f7344df833a56efdaa49de5b','{\"id\": \"evt_4eb1f6f0f7344df833a56efdaa49de5b\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 28, \"contact_id\": 11, \"created_at\": \"2026-10-09T12:09:34Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791547774, \"created_at\": \"2026-10-09T12:09:34Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',721,'failed','2026-10-09 12:09:34'),(61,2,1,'lead.created','evt_e0fc21f5840804507069740aa53dca4f','{\"id\": \"evt_e0fc21f5840804507069740aa53dca4f\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 28, \"contact_id\": 11, \"created_at\": \"2026-10-09T12:09:34Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791547774, \"created_at\": \"2026-10-09T12:09:34Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',504,'failed','2026-10-09 12:09:35'),(62,3,1,'lead.created','evt_86bb7cd2a91974736680c674668bc29b','{\"id\": \"evt_86bb7cd2a91974736680c674668bc29b\", \"data\": {\"name\": \"Sarah Connor\", \"email\": \"sarah.connor@cyberdyne.test\", \"phone\": \"+1 555-0199\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget_automation_test\", \"lead_id\": 28, \"contact_id\": 11, \"created_at\": \"2026-10-09T12:09:34Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791547775, \"created_at\": \"2026-10-09T12:09:35Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',539,'failed','2026-10-09 12:09:35'),(63,1,1,'lead.created','evt_1de98edeb53397b075d18ed8516a3eb8','{\"id\": \"evt_1de98edeb53397b075d18ed8516a3eb8\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 29, \"contact_id\": 14, \"created_at\": \"2026-10-09T12:09:36Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791547776, \"created_at\": \"2026-10-09T12:09:36Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',521,'failed','2026-10-09 12:09:37'),(64,2,1,'lead.created','evt_9029489db1ab811dcf292466a7180d8e','{\"id\": \"evt_9029489db1ab811dcf292466a7180d8e\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 29, \"contact_id\": 14, \"created_at\": \"2026-10-09T12:09:36Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791547777, \"created_at\": \"2026-10-09T12:09:37Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',470,'failed','2026-10-09 12:09:37'),(65,3,1,'lead.created','evt_0ed26760c1077fee24dd2b9f42d2700f','{\"id\": \"evt_0ed26760c1077fee24dd2b9f42d2700f\", \"data\": {\"name\": \"John Doe\", \"email\": \"john.doe@test.com\", \"phone\": \"\", \"score\": 0, \"bot_id\": 1, \"source\": \"widget\", \"lead_id\": 29, \"contact_id\": 14, \"created_at\": \"2026-10-09T12:09:36Z\", \"conversation_id\": null}, \"event\": \"lead.created\", \"timestamp\": 1791547777, \"created_at\": \"2026-10-09T12:09:37Z\", \"organization_id\": 1}',404,'{\"success\":false,\"error\":{\"message\":\"Token \\\"multi-tenant-test-lead-hook\\\" not found\",\"id\":\"\"}}','HTTP response code 404',515,'failed','2026-10-09 12:09:38');
/*!40000 ALTER TABLE `webhook_deliveries` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `webhooks`
--

DROP TABLE IF EXISTS `webhooks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `webhooks` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint unsigned NOT NULL,
  `name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `url` varchar(2048) COLLATE utf8mb4_unicode_ci NOT NULL,
  `secret` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `events` json NOT NULL,
  `status` enum('active','inactive') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_webhooks_org_status` (`organization_id`,`status`),
  CONSTRAINT `fk_webhooks_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `webhooks`
--

LOCK TABLES `webhooks` WRITE;
/*!40000 ALTER TABLE `webhooks` DISABLE KEYS */;
INSERT INTO `webhooks` VALUES (1,1,'Production Lead Webhook','https://webhook.site/multi-tenant-test-lead-hook','whsec_6fefcf8c77c836da386384ff7f08eb6b4b7709e4d0773634','[\"lead.created\", \"conversation.created\", \"contact.created\"]','active','2026-10-09 07:46:32','2026-10-09 07:46:34'),(2,1,'Production Lead Webhook','https://webhook.site/multi-tenant-test-lead-hook','whsec_80f65280dee89b1fa3ddbcf6877bf4f925c592b1ad0a852e','[\"lead.created\", \"conversation.created\", \"contact.created\"]','active','2026-10-09 07:48:06','2026-10-09 07:48:07'),(3,1,'Production Lead Webhook','https://webhook.site/multi-tenant-test-lead-hook','whsec_ece3adba600a17f72bf652df2f36977cda7d9bf208d22ddb','[\"lead.created\", \"conversation.created\", \"contact.created\"]','active','2026-10-09 07:48:46','2026-10-09 08:58:39');
/*!40000 ALTER TABLE `webhooks` ENABLE KEYS */;
UNLOCK TABLES;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-10-12  6:35:34
