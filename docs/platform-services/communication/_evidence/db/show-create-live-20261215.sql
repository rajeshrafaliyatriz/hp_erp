-- g2g_comm_message (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_comm_message` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `idempotency_key` char(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'communicator',
  `type_key` varchar(96) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `module` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `channel` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `account_key` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `recipient_user_id` bigint(20) unsigned DEFAULT NULL,
  `to_address` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `to_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `subject` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `body` longtext COLLATE utf8mb4_unicode_ci,
  `template_ref` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `variables` text COLLATE utf8mb4_unicode_ci,
  `state` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason_code` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `why` text COLLATE utf8mb4_unicode_ci,
  `provider_message_id` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attempt` smallint(5) unsigned NOT NULL DEFAULT '0',
  `not_before` datetime DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `claimed_by` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lease_expires_at` datetime DEFAULT NULL,
  `requested_by` bigint(20) unsigned DEFAULT NULL,
  `run_ref` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `read_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_msg_idem` (`sub_institute_id`,`idempotency_key`),
  KEY `g2g_comm_msg_due` (`sub_institute_id`,`state`,`not_before`),
  KEY `g2g_comm_msg_created` (`sub_institute_id`,`created_at`),
  KEY `g2g_comm_msg_module` (`sub_institute_id`,`module`,`created_at`),
  KEY `g2g_comm_msg_person` (`sub_institute_id`,`recipient_user_id`,`created_at`),
  KEY `g2g_comm_msg_lease` (`state`,`lease_expires_at`),
  KEY `g2g_comm_msg_provider` (`provider_message_id`(64))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_event (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_comm_event` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `message_id` bigint(20) unsigned NOT NULL,
  `event_key` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `state` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `detail` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_evt_once` (`message_id`,`event_key`),
  KEY `g2g_comm_evt_msg_at` (`message_id`,`at`),
  KEY `g2g_comm_evt_tenant` (`sub_institute_id`,`at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_heartbeat (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_comm_heartbeat` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `host` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `last_tick_at` datetime(3) DEFAULT NULL,
  `last_ok_at` datetime(3) DEFAULT NULL,
  `ticks` bigint(20) unsigned NOT NULL DEFAULT '0',
  `last_duration_ms` int(10) unsigned NOT NULL DEFAULT '0',
  `last_summary` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_error` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_hb_host` (`host`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_template (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_comm_template` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `type_key` varchar(96) COLLATE utf8mb4_unicode_ci NOT NULL,
  `channel` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `locale` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'en',
  `subject` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `body` longtext COLLATE utf8mb4_unicode_ci,
  `action_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `dlt_entity_id` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dlt_header` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dlt_template_id` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `wa_template_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `wa_category` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `wa_language` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `wa_approval` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `wa_params` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `version` int(10) unsigned NOT NULL DEFAULT '1',
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_tpl_once` (`sub_institute_id`,`type_key`,`channel`,`locale`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_account (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_comm_account` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `channel` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `driver` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner_kind` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner_ref` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `label` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `identity` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `credentials` longtext COLLATE utf8mb4_unicode_ci,
  `state` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'connected',
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `g2g_comm_acc_owner` (`sub_institute_id`,`channel`,`owner_kind`,`owner_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_account_health (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_comm_account_health` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `account_key` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `last_ok_at` datetime DEFAULT NULL,
  `last_error_at` datetime DEFAULT NULL,
  `last_tested_at` datetime DEFAULT NULL,
  `last_error` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_health_once` (`sub_institute_id`,`account_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

