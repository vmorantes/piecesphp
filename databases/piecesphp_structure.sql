-- Adminer 5.4.2 MariaDB 10.11.14-MariaDB-0ubuntu0.24.04.1 dump

SET NAMES utf8;
SET time_zone = '+00:00';
SET foreign_key_checks = 0;
SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';

SET NAMES utf8mb4;

DROP TABLE IF EXISTS `actions_log`;
CREATE TABLE `actions_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `textMessage` text NOT NULL,
  `textMessageVariables` longtext NOT NULL,
  `referenceColumn` text DEFAULT NULL,
  `referenceValue` text DEFAULT NULL,
  `referenceSource` text DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `createdAt` datetime NOT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `createdBy` (`createdBy`),
  KEY `createdAt` (`createdAt`),
  CONSTRAINT `actions_log_ibfk_1` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `built_in_banner_elements`;
CREATE TABLE `built_in_banner_elements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` text DEFAULT NULL,
  `content` text DEFAULT NULL,
  `link` text DEFAULT NULL,
  `desktopImage` text NOT NULL,
  `mobileImage` text DEFAULT NULL,
  `orderPosition` int(11) NOT NULL,
  `folder` text NOT NULL,
  `startDate` datetime DEFAULT NULL,
  `endDate` datetime DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `modifiedBy` bigint(20) DEFAULT NULL,
  `status` int(11) NOT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `createdBy` (`createdBy`),
  KEY `modifiedBy` (`modifiedBy`),
  CONSTRAINT `built_in_banner_elements_ibfk_1` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `built_in_banner_elements_ibfk_2` FOREIGN KEY (`modifiedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `documents_elements`;
CREATE TABLE `documents_elements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `preferSlug` text DEFAULT NULL,
  `documentType` int(11) NOT NULL,
  `documentName` text NOT NULL,
  `description` text NOT NULL,
  `document` text NOT NULL,
  `documentImage` text NOT NULL,
  `folder` text NOT NULL,
  `status` int(11) NOT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `modifiedBy` bigint(20) DEFAULT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `documentType` (`documentType`),
  KEY `createdBy` (`createdBy`),
  KEY `modifiedBy` (`modifiedBy`),
  CONSTRAINT `documents_elements_ibfk_1` FOREIGN KEY (`documentType`) REFERENCES `forms_document_types` (`id`),
  CONSTRAINT `documents_elements_ibfk_2` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `documents_elements_ibfk_3` FOREIGN KEY (`modifiedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `forms_categories`;
CREATE TABLE `forms_categories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `preferSlug` text DEFAULT NULL,
  `categoryName` text NOT NULL,
  `folder` text NOT NULL,
  `status` int(11) NOT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `modifiedBy` bigint(20) DEFAULT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `createdBy` (`createdBy`),
  KEY `modifiedBy` (`modifiedBy`),
  CONSTRAINT `forms_categories_ibfk_1` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `forms_categories_ibfk_2` FOREIGN KEY (`modifiedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `forms_document_types`;
CREATE TABLE `forms_document_types` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `preferSlug` text DEFAULT NULL,
  `documentTypeName` text NOT NULL,
  `folder` text NOT NULL,
  `status` int(11) NOT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `modifiedBy` bigint(20) DEFAULT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `createdBy` (`createdBy`),
  KEY `modifiedBy` (`modifiedBy`),
  CONSTRAINT `forms_document_types_ibfk_1` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `forms_document_types_ibfk_2` FOREIGN KEY (`modifiedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `locations_cities`;
CREATE TABLE `locations_cities` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(255) DEFAULT NULL,
  `state` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `active` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `state` (`state`),
  CONSTRAINT `locations_cities_ibfk_1` FOREIGN KEY (`state`) REFERENCES `locations_states` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `locations_countries`;
CREATE TABLE `locations_countries` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(255) DEFAULT NULL,
  `phoneCode` varchar(10) DEFAULT NULL,
  `demonym` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `region` text DEFAULT NULL,
  `active` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `locations_points`;
CREATE TABLE `locations_points` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `city` int(11) NOT NULL,
  `address` text NOT NULL,
  `name` varchar(255) NOT NULL,
  `latitude` double NOT NULL,
  `longitude` double NOT NULL,
  `active` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `city` (`city`),
  CONSTRAINT `locations_points_ibfk_1` FOREIGN KEY (`city`) REFERENCES `locations_cities` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `locations_states`;
CREATE TABLE `locations_states` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(255) DEFAULT NULL,
  `country` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `active` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `country` (`country`),
  CONSTRAINT `locations_states_ibfk_1` FOREIGN KEY (`country`) REFERENCES `locations_countries` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `login_attempts`;
CREATE TABLE `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `userID` bigint(20) DEFAULT NULL,
  `usernameAttempt` varchar(255) NOT NULL,
  `success` int(11) NOT NULL,
  `ip` varchar(255) NOT NULL,
  `ipGroup` varchar(64) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `date` datetime NOT NULL,
  `extraData` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `userID` (`userID`),
  KEY `date` (`date`),
  KEY `ipGroupDate` (`ipGroup`,`date`),
  KEY `usernameAttemptDate` (`usernameAttempt`,`date`),
  CONSTRAINT `login_attempts_ibfk_1` FOREIGN KEY (`userID`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `newsletter_sucribers`;
CREATE TABLE `newsletter_sucribers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` text NOT NULL,
  `email` text NOT NULL,
  `acceptUpdates` int(11) NOT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `news_categories`;
CREATE TABLE `news_categories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `preferSlug` text DEFAULT NULL,
  `name` text NOT NULL,
  `iconImage` text NOT NULL,
  `color` text NOT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `news_elements`;
CREATE TABLE `news_elements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `preferSlug` text DEFAULT NULL,
  `newsTitle` text NOT NULL,
  `profilesTarget` longtext NOT NULL,
  `content` text NOT NULL,
  `category` int(11) NOT NULL,
  `folder` text NOT NULL,
  `startDate` datetime DEFAULT NULL,
  `endDate` datetime DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `modifiedBy` bigint(20) DEFAULT NULL,
  `status` int(11) NOT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `category` (`category`),
  KEY `createdBy` (`createdBy`),
  KEY `modifiedBy` (`modifiedBy`),
  CONSTRAINT `news_elements_ibfk_1` FOREIGN KEY (`category`) REFERENCES `news_categories` (`id`),
  CONSTRAINT `news_elements_ibfk_2` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `news_elements_ibfk_3` FOREIGN KEY (`modifiedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `news_readed_relationship`;
CREATE TABLE `news_readed_relationship` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `news` int(11) DEFAULT NULL,
  `readerUser` bigint(20) DEFAULT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `news` (`news`),
  KEY `readerUser` (`readerUser`),
  CONSTRAINT `news_readed_relationship_ibfk_1` FOREIGN KEY (`news`) REFERENCES `news_elements` (`id`),
  CONSTRAINT `news_readed_relationship_ibfk_2` FOREIGN KEY (`readerUser`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `organizations_elements`;
CREATE TABLE `organizations_elements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `preferSlug` text DEFAULT NULL,
  `code` varchar(10) NOT NULL,
  `name` text NOT NULL,
  `nit` text NOT NULL,
  `size` text DEFAULT NULL,
  `activitySector` text DEFAULT NULL,
  `actionLines` longtext DEFAULT NULL,
  `esal` text DEFAULT NULL,
  `country` int(11) DEFAULT NULL,
  `city` int(11) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `phone` text DEFAULT NULL,
  `linkedinLink` text DEFAULT NULL,
  `websiteLink` text DEFAULT NULL,
  `informativeEmail` text DEFAULT NULL,
  `billingEmail` text DEFAULT NULL,
  `logo` text DEFAULT NULL,
  `rut` text DEFAULT NULL,
  `folder` text NOT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `modifiedBy` bigint(20) DEFAULT NULL,
  `status` int(11) NOT NULL,
  `publicVisible` tinyint(4) NOT NULL DEFAULT 1,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`),
  KEY `city` (`city`),
  KEY `createdBy` (`createdBy`),
  KEY `modifiedBy` (`modifiedBy`),
  KEY `country` (`country`),
  CONSTRAINT `organizations_elements_ibfk_1` FOREIGN KEY (`country`) REFERENCES `locations_countries` (`id`),
  CONSTRAINT `organizations_elements_ibfk_2` FOREIGN KEY (`city`) REFERENCES `locations_cities` (`id`),
  CONSTRAINT `organizations_elements_ibfk_3` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `organizations_elements_ibfk_4` FOREIGN KEY (`modifiedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_ai_usage`;
CREATE TABLE `pcsphp_ai_usage` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `capability` varchar(64) NOT NULL,
  `provider` varchar(64) NOT NULL,
  `model` varchar(128) NOT NULL DEFAULT '',
  `periodStart` datetime NOT NULL,
  `tokens` bigint(20) NOT NULL,
  `inputTokens` bigint(20) NOT NULL DEFAULT 0,
  `outputTokens` bigint(20) NOT NULL DEFAULT 0,
  `reportedCostUsd` double NOT NULL DEFAULT 0,
  `requests` int(11) NOT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `capabilityProviderModelPeriod` (`capability`,`provider`,`model`,`periodStart`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_app_config`;
CREATE TABLE `pcsphp_app_config` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `value` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_db_updates`;
CREATE TABLE `pcsphp_db_updates` (
  `name` varchar(191) NOT NULL,
  `sha1` char(40) NOT NULL,
  `statements` int(11) NOT NULL,
  `appliedAt` datetime NOT NULL,
  `mode` varchar(16) NOT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_jobs_queue`;
CREATE TABLE `pcsphp_jobs_queue` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(191) NOT NULL,
  `data` longtext DEFAULT NULL,
  `status` varchar(16) NOT NULL,
  `attempts` int(11) NOT NULL,
  `maxAttempts` int(11) NOT NULL,
  `errorMessage` text DEFAULT NULL,
  `createdAt` datetime DEFAULT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `scheduledAt` datetime DEFAULT NULL,
  `startedAt` datetime DEFAULT NULL,
  `finishedAt` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `statusScheduledAtCreatedAt` (`status`,`scheduledAt`,`createdAt`),
  KEY `statusStartedAt` (`status`,`startedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_mail_log`;
CREATE TABLE `pcsphp_mail_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `sentAt` datetime NOT NULL,
  `recipients` text NOT NULL,
  `subject` text DEFAULT NULL,
  `origin` text DEFAULT NULL,
  `delivery` text NOT NULL,
  `result` text NOT NULL,
  `reason` text DEFAULT NULL,
  `body` longtext DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_mcp_api_key_usage`;
CREATE TABLE `pcsphp_mcp_api_key_usage` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `keyId` bigint(20) NOT NULL,
  `period` varchar(8) NOT NULL,
  `periodStart` datetime NOT NULL,
  `calls` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `keyPeriod` (`keyId`,`period`,`periodStart`),
  KEY `periodStart` (`period`,`periodStart`),
  CONSTRAINT `pcsphp_mcp_api_key_usage_ibfk_1` FOREIGN KEY (`keyId`) REFERENCES `pcsphp_mcp_api_keys` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_mcp_api_keys`;
CREATE TABLE `pcsphp_mcp_api_keys` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `owner` bigint(20) NOT NULL,
  `label` varchar(100) NOT NULL,
  `selector` varchar(16) NOT NULL,
  `verifierHash` varchar(64) NOT NULL,
  `tools` longtext NOT NULL,
  `createdAt` datetime NOT NULL,
  `createdBy` bigint(20) DEFAULT NULL,
  `expiresAt` datetime DEFAULT NULL,
  `revokedAt` datetime DEFAULT NULL,
  `revokedBy` bigint(20) DEFAULT NULL,
  `lastUsedAt` datetime DEFAULT NULL,
  `lastUsedIp` varchar(45) DEFAULT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `selector` (`selector`),
  KEY `owner` (`owner`),
  KEY `createdBy` (`createdBy`),
  KEY `revokedBy` (`revokedBy`),
  CONSTRAINT `pcsphp_mcp_api_keys_ibfk_1` FOREIGN KEY (`owner`) REFERENCES `pcsphp_users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pcsphp_mcp_api_keys_ibfk_2` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pcsphp_mcp_api_keys_ibfk_3` FOREIGN KEY (`revokedBy`) REFERENCES `pcsphp_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_mcp_upload_tickets`;
CREATE TABLE `pcsphp_mcp_upload_tickets` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `ticketId` varchar(32) NOT NULL,
  `tokenHash` varchar(64) NOT NULL,
  `apiKey` bigint(20) NOT NULL,
  `owner` bigint(20) NOT NULL,
  `tool` varchar(64) NOT NULL,
  `arguments` longtext NOT NULL,
  `createdAt` datetime NOT NULL,
  `expiresAt` datetime NOT NULL,
  `consumedAt` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ticketId` (`ticketId`),
  UNIQUE KEY `tokenHash` (`tokenHash`),
  KEY `liveByKey` (`apiKey`,`consumedAt`,`expiresAt`),
  KEY `owner` (`owner`),
  CONSTRAINT `pcsphp_mcp_upload_tickets_ibfk_1` FOREIGN KEY (`apiKey`) REFERENCES `pcsphp_mcp_api_keys` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pcsphp_mcp_upload_tickets_ibfk_2` FOREIGN KEY (`owner`) REFERENCES `pcsphp_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_notifications`;
CREATE TABLE `pcsphp_notifications` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user` bigint(20) NOT NULL,
  `kind` varchar(64) NOT NULL,
  `level` varchar(16) NOT NULL,
  `langGroup` varchar(64) NOT NULL,
  `titleKey` text NOT NULL,
  `bodyKey` text DEFAULT NULL,
  `params` longtext DEFAULT NULL,
  `routeName` varchar(191) DEFAULT NULL,
  `routeParams` longtext DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  `readAt` datetime DEFAULT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `userReadAt` (`user`,`readAt`),
  KEY `userCreatedAt` (`user`,`createdAt`),
  CONSTRAINT `pcsphp_notifications_ibfk_1` FOREIGN KEY (`user`) REFERENCES `pcsphp_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_recovery_password`;
CREATE TABLE `pcsphp_recovery_password` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `code` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `expired` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_task_runs`;
CREATE TABLE `pcsphp_task_runs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `taskName` varchar(191) NOT NULL,
  `slot` datetime DEFAULT NULL,
  `triggeredBy` varchar(16) NOT NULL,
  `status` varchar(24) NOT NULL,
  `attempt` int(11) NOT NULL DEFAULT 1,
  `startedAt` datetime NOT NULL,
  `finishedAt` datetime DEFAULT NULL,
  `durationMs` int(11) DEFAULT NULL,
  `message` varchar(500) DEFAULT NULL,
  `host` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `taskNameStartedAt` (`taskName`,`startedAt`),
  KEY `startedAt` (`startedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_tickets_log`;
CREATE TABLE `pcsphp_tickets_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `type` varchar(255) DEFAULT NULL,
  `information` longtext DEFAULT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_tokens`;
CREATE TABLE `pcsphp_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `token` text NOT NULL,
  `type` varchar(255) NOT NULL,
  `selector` varchar(32) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `selector` (`selector`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_users`;
CREATE TABLE `pcsphp_users` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `organization` int(11) DEFAULT NULL,
  `username` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `firstname` varchar(255) NOT NULL,
  `secondname` varchar(255) DEFAULT NULL,
  `firstLastname` varchar(255) NOT NULL,
  `secondLastname` varchar(255) DEFAULT NULL,
  `email` varchar(255) NOT NULL,
  `meta` text DEFAULT NULL,
  `type` int(3) NOT NULL,
  `status` int(3) NOT NULL DEFAULT 1,
  `failedAttempts` int(1) NOT NULL DEFAULT 0,
  `createdAt` datetime NOT NULL DEFAULT current_timestamp(),
  `modifiedAt` datetime NOT NULL DEFAULT current_timestamp(),
  `sessionsValidFrom` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `organization` (`organization`),
  CONSTRAINT `pcsphp_users_ibfk_1` FOREIGN KEY (`organization`) REFERENCES `organizations_elements` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_user_sessions`;
CREATE TABLE `pcsphp_user_sessions` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `userID` int(11) NOT NULL,
  `sessionHash` char(64) NOT NULL,
  `createdAt` datetime NOT NULL,
  `lastActivityAt` datetime NOT NULL,
  `expiresAt` datetime NOT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `userAgent` varchar(255) DEFAULT NULL,
  `closedAt` datetime DEFAULT NULL,
  `closedBy` int(11) DEFAULT NULL,
  `closeReason` varchar(32) DEFAULT NULL,
  `kind` varchar(8) NOT NULL DEFAULT 'web',
  `deviceKey` text DEFAULT NULL,
  `refreshSelector` char(22) COLLATE utf8mb4_bin DEFAULT NULL,
  `refreshHash` char(64) DEFAULT NULL,
  `refreshPrevHash` char(64) DEFAULT NULL,
  `refreshPending` text DEFAULT NULL,
  `refreshLastTimestamp` bigint(20) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sessionHash` (`sessionHash`),
  UNIQUE KEY `refreshSelector` (`refreshSelector`),
  KEY `userID` (`userID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_users_otp_secrets`;
CREATE TABLE `pcsphp_users_otp_secrets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user` bigint(20) NOT NULL,
  `secret` text NOT NULL,
  `intervalTOTP` int(11) NOT NULL,
  `oneUseCode` text NOT NULL,
  `maxDate` datetime DEFAULT NULL,
  `method` text NOT NULL,
  `twoAuthFactor` text NOT NULL,
  `twoAuthFactorQRViewed` int(1) NOT NULL DEFAULT 0,
  `twoAuthFactorAlias` text DEFAULT NULL,
  `twoAuthFactorSecurityCode` text NOT NULL,
  PRIMARY KEY (`id`),
  KEY `user` (`user`),
  CONSTRAINT `pcsphp_users_otp_secrets_ibfk_1` FOREIGN KEY (`user`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `pcsphp_user_problems`;
CREATE TABLE `pcsphp_user_problems` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `code` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `expired` datetime NOT NULL,
  `type` varchar(255) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `publications_attachments`;
CREATE TABLE `publications_attachments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `publication` int(11) NOT NULL,
  `attachmentName` text NOT NULL,
  `fileLocation` text NOT NULL,
  `lang` text NOT NULL,
  `folder` text NOT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `modifiedBy` bigint(20) DEFAULT NULL,
  `status` int(11) NOT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `publication` (`publication`),
  KEY `createdBy` (`createdBy`),
  KEY `modifiedBy` (`modifiedBy`),
  CONSTRAINT `publications_attachments_ibfk_1` FOREIGN KEY (`publication`) REFERENCES `publications_elements` (`id`),
  CONSTRAINT `publications_attachments_ibfk_2` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `publications_attachments_ibfk_3` FOREIGN KEY (`modifiedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `publications_categories`;
CREATE TABLE `publications_categories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `preferSlug` text DEFAULT NULL,
  `name` text NOT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `publications_elements`;
CREATE TABLE `publications_elements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `preferSlug` text DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `content` text NOT NULL,
  `seoDescription` text DEFAULT NULL,
  `author` bigint(20) NOT NULL,
  `category` int(11) NOT NULL,
  `mainImage` text NOT NULL,
  `thumbImage` text NOT NULL,
  `ogImage` text NOT NULL,
  `folder` text NOT NULL,
  `visits` int(11) NOT NULL,
  `publicDate` datetime NOT NULL,
  `startDate` datetime DEFAULT NULL,
  `endDate` datetime DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `modifiedBy` bigint(20) DEFAULT NULL,
  `status` int(11) NOT NULL,
  `featured` int(11) NOT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `author` (`author`),
  KEY `category` (`category`),
  KEY `createdBy` (`createdBy`),
  KEY `modifiedBy` (`modifiedBy`),
  CONSTRAINT `publications_elements_ibfk_1` FOREIGN KEY (`author`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `publications_elements_ibfk_2` FOREIGN KEY (`category`) REFERENCES `publications_categories` (`id`),
  CONSTRAINT `publications_elements_ibfk_3` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `publications_elements_ibfk_4` FOREIGN KEY (`modifiedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `system_approvals_elements`;
CREATE TABLE `system_approvals_elements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `referenceAlias` text NOT NULL,
  `referenceValue` varchar(191) NOT NULL,
  `referenceTable` varchar(191) NOT NULL,
  `referenceDate` text NOT NULL,
  `reason` text DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  `approvalAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `approvalBy` bigint(20) DEFAULT NULL,
  `status` text NOT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `createdBy` (`createdBy`),
  KEY `approvalBy` (`approvalBy`),
  KEY `reference` (`referenceTable`,`referenceValue`),
  CONSTRAINT `system_approvals_elements_ibfk_1` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `system_approvals_elements_ibfk_2` FOREIGN KEY (`approvalBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `time_on_platform`;
CREATE TABLE `time_on_platform` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `userID` bigint(20) NOT NULL,
  `minutes` double NOT NULL,
  PRIMARY KEY (`id`),
  KEY `userID` (`userID`),
  CONSTRAINT `time_on_platform_ibfk_1` FOREIGN KEY (`userID`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `user_system_profile`;
CREATE TABLE `user_system_profile` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `preferSlug` text DEFAULT NULL,
  `jobPosition` text DEFAULT NULL,
  `phoneCode` text DEFAULT NULL,
  `phoneNumber` text DEFAULT NULL,
  `nationality` text DEFAULT NULL,
  `linkedinLink` text DEFAULT NULL,
  `websiteLink` text DEFAULT NULL,
  `country` int(11) DEFAULT NULL,
  `city` int(11) DEFAULT NULL,
  `latitude` double DEFAULT NULL,
  `longitude` double DEFAULT NULL,
  `publicVisible` tinyint(4) NOT NULL DEFAULT 1,
  `belongsTo` bigint(20) NOT NULL,
  `createdAt` datetime NOT NULL,
  `updatedAt` datetime DEFAULT NULL,
  `createdBy` bigint(20) NOT NULL,
  `modifiedBy` bigint(20) DEFAULT NULL,
  `meta` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `country` (`country`),
  KEY `city` (`city`),
  KEY `belongsTo` (`belongsTo`),
  KEY `createdBy` (`createdBy`),
  KEY `modifiedBy` (`modifiedBy`),
  KEY `geo` (`longitude`,`latitude`),
  CONSTRAINT `user_system_profile_ibfk_1` FOREIGN KEY (`country`) REFERENCES `locations_countries` (`id`),
  CONSTRAINT `user_system_profile_ibfk_2` FOREIGN KEY (`city`) REFERENCES `locations_cities` (`id`),
  CONSTRAINT `user_system_profile_ibfk_3` FOREIGN KEY (`belongsTo`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `user_system_profile_ibfk_4` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
  CONSTRAINT `user_system_profile_ibfk_5` FOREIGN KEY (`modifiedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


DROP TABLE IF EXISTS `user_type_archive`;
CREATE TABLE `user_type_archive` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user` bigint(20) NOT NULL,
  `fromType` int(11) NOT NULL,
  `toType` int(11) NOT NULL,
  `archivedAt` datetime NOT NULL,
  `archivedBy` bigint(20) DEFAULT NULL,
  `payload` longtext NOT NULL,
  `restoredAt` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user` (`user`),
  KEY `archivedBy` (`archivedBy`),
  CONSTRAINT `user_type_archive_ibfk_1` FOREIGN KEY (`user`) REFERENCES `pcsphp_users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `user_type_archive_ibfk_2` FOREIGN KEY (`archivedBy`) REFERENCES `pcsphp_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;


-- 2026-08-22 18:22:37 UTC
