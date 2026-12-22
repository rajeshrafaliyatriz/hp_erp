-- SHOW CREATE TABLE as host 202.47.117.220 / hp_erp really has it, measured 2026-12-14T12:27:49+00:00

-- smtp_details
CREATE TABLE `smtp_details` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `label` varchar(191) DEFAULT NULL,
  `module_key` varchar(60) NOT NULL DEFAULT 'default',
  `gmail` varchar(191) NOT NULL,
  `from_name` varchar(191) DEFAULT NULL,
  `password` text NOT NULL,
  `server_address` varchar(191) NOT NULL,
  `port` varchar(191) NOT NULL,
  `sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `deleted_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `smtp_details_tenant_module_unique` (`sub_institute_id`,`module_key`),
  KEY `smtp_details_sub_institute_id_index` (`sub_institute_id`),
  KEY `smtp_details_created_by_index` (`created_by`),
  KEY `smtp_details_updated_by_index` (`updated_by`),
  KEY `smtp_details_deleted_by_index` (`deleted_by`),
  CONSTRAINT `smtp_details_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `smtp_details_deleted_by_foreign` FOREIGN KEY (`deleted_by`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `smtp_details_sub_institute_id_foreign` FOREIGN KEY (`sub_institute_id`) REFERENCES `school_setup` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `smtp_details_updated_by_foreign` FOREIGN KEY (`updated_by`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_integration_credentials
CREATE TABLE `g2g_integration_credentials` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `provider_key` varchar(64) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'not_configured',
  `config` longtext DEFAULT NULL,
  `last_tested_at` timestamp NULL DEFAULT NULL,
  `last_test_message` varchar(500) DEFAULT NULL,
  `created_by` varchar(191) DEFAULT NULL,
  `updated_by` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_ic_tenant_provider_unique` (`sub_institute_id`,`provider_key`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- sms_api_details
CREATE TABLE `sms_api_details` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `url` text NOT NULL,
  `pram` text NOT NULL,
  `mobile_var` text NOT NULL,
  `text_var` text NOT NULL,
  `last_var` text DEFAULT NULL,
  `sub_institute_id` int(11) NOT NULL DEFAULT 0,
  `is_active` int(11) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- whatapp_user_details
CREATE TABLE `whatapp_user_details` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `user_whatsapp_no` varchar(20) DEFAULT NULL,
  `user_whatsapp_sid` varchar(191) DEFAULT NULL,
  `user_whatsapp_token` varchar(191) DEFAULT NULL,
  `cloud_api_phone_number_id` varchar(191) DEFAULT NULL,
  `api_type` varchar(50) DEFAULT 'cloud_api',
  `cloud_api_access_token` text DEFAULT NULL,
  `api_version` varchar(20) DEFAULT 'v25.0',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_by_name` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `whatapp_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- crm_emails
CREATE TABLE `crm_emails` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `to_address` varchar(191) NOT NULL,
  `template_id` bigint(20) unsigned DEFAULT NULL,
  `campaign_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'Draft',
  `sent_at` timestamp NULL DEFAULT NULL,
  `failure_reason` text DEFAULT NULL,
  `assigned_to` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `message_id` varchar(191) DEFAULT NULL,
  `direction` varchar(10) NOT NULL DEFAULT 'outbound',
  `from_address` varchar(191) DEFAULT NULL,
  `in_reply_to_inbound_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crm_emails_legacy_id_index` (`legacy_id`),
  KEY `crm_emails_template_id_index` (`template_id`),
  KEY `crm_emails_assigned_to_index` (`assigned_to`),
  KEY `crm_emails_sub_institute_id_index` (`sub_institute_id`),
  KEY `crm_emails_campaign_id_index` (`campaign_id`),
  KEY `crm_emails_message_id_index` (`message_id`),
  KEY `crm_emails_in_reply_to_inbound_id_index` (`in_reply_to_inbound_id`),
  CONSTRAINT `crm_emails_template_id_foreign` FOREIGN KEY (`template_id`) REFERENCES `crm_email_templates` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=519 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- crm_email_links
CREATE TABLE `crm_email_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `email_id` bigint(20) unsigned NOT NULL,
  `linked_type` varchar(40) NOT NULL,
  `linked_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `crm_email_links_email_id_linked_type_linked_id_unique` (`email_id`,`linked_type`,`linked_id`),
  KEY `crm_email_links_linked_type_linked_id_index` (`linked_type`,`linked_id`),
  KEY `crm_email_links_email_id_index` (`email_id`),
  KEY `crm_email_links_sub_institute_id_index` (`sub_institute_id`),
  CONSTRAINT `crm_email_links_email_id_foreign` FOREIGN KEY (`email_id`) REFERENCES `crm_emails` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=541 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- crm_email_templates
CREATE TABLE `crm_email_templates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(191) NOT NULL,
  `folder` varchar(100) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `assigned_to` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `deleted_by` bigint(20) unsigned DEFAULT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crm_email_templates_legacy_id_index` (`legacy_id`),
  KEY `crm_email_templates_assigned_to_index` (`assigned_to`),
  KEY `crm_email_templates_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- crm_sms_log
CREATE TABLE `crm_sms_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `to_number` varchar(30) NOT NULL,
  `message` text NOT NULL,
  `status` enum('queued','sent','failed') NOT NULL DEFAULT 'queued',
  `error_reason` text DEFAULT NULL,
  `related_type` varchar(30) DEFAULT NULL,
  `related_id` bigint(20) unsigned DEFAULT NULL,
  `sent_by` bigint(20) unsigned DEFAULT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crm_sms_log_related_type_related_id_index` (`related_type`,`related_id`),
  KEY `crm_sms_log_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=29 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- crm_inbound_events
CREATE TABLE `crm_inbound_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  `provider` varchar(30) NOT NULL,
  `provider_event_id` varchar(191) NOT NULL,
  `type` varchar(12) NOT NULL,
  `bounce_type` varchar(4) DEFAULT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'unmatched',
  `lead_id` bigint(20) unsigned DEFAULT NULL,
  `email_id` bigint(20) unsigned DEFAULT NULL,
  `inbound_email_id` bigint(20) unsigned DEFAULT NULL,
  `classification` varchar(30) DEFAULT NULL,
  `classified_at` timestamp NULL DEFAULT NULL,
  `payload` mediumtext DEFAULT NULL,
  `detail` varchar(500) DEFAULT NULL,
  `error` varchar(500) DEFAULT NULL,
  `received_at` timestamp NULL DEFAULT NULL,
  `processed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `crm_inbound_events_unique` (`provider`,`provider_event_id`),
  KEY `crm_inbound_events_lead_idx` (`sub_institute_id`,`lead_id`)
) ENGINE=InnoDB AUTO_INCREMENT=206 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- gtm_outreach_messages
CREATE TABLE `gtm_outreach_messages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `account_id` bigint(20) unsigned NOT NULL,
  `contact_id` bigint(20) unsigned NOT NULL,
  `deal_id` bigint(20) unsigned DEFAULT NULL,
  `analysis_id` bigint(20) unsigned DEFAULT NULL,
  `sequence_key` varchar(40) DEFAULT NULL,
  `step` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `due_at` timestamp NULL DEFAULT NULL,
  `to_email` varchar(191) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `body` longtext NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `submitted_at` timestamp NULL DEFAULT NULL,
  `approved_by` bigint(20) unsigned DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `approved_hash` varchar(64) DEFAULT NULL,
  `decided_by` bigint(20) unsigned DEFAULT NULL,
  `decision_note` text DEFAULT NULL,
  `sent_at` timestamp NULL DEFAULT NULL,
  `provider_message_id` varchar(255) DEFAULT NULL,
  `error` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `campaign_id` bigint(20) unsigned DEFAULT NULL,
  `scheduled_for` timestamp NULL DEFAULT NULL,
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `last_attempt_at` timestamp NULL DEFAULT NULL,
  `next_attempt_at` timestamp NULL DEFAULT NULL,
  `outcome` varchar(12) DEFAULT NULL,
  `outcome_at` timestamp NULL DEFAULT NULL,
  `outcome_detail` varchar(255) DEFAULT NULL,
  `product_master_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `gtm_outreach_tenant_status_idx` (`sub_institute_id`,`status`),
  KEY `gtm_outreach_tenant_contact_idx` (`sub_institute_id`,`contact_id`),
  KEY `gtm_outreach_tenant_sequence_idx` (`sub_institute_id`,`sequence_key`),
  KEY `gtm_outreach_campaign_idx` (`campaign_id`),
  KEY `gtm_outreach_tenant_product` (`sub_institute_id`,`product_master_id`),
  KEY `gtm_outreach_provider_message_idx` (`provider_message_id`(191)),
  KEY `gtm_outreach_status_scheduled_idx` (`status`,`scheduled_for`)
) ENGINE=InnoDB AUTO_INCREMENT=192 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- gtm_outreach_attempts
CREATE TABLE `gtm_outreach_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `message_id` bigint(20) unsigned NOT NULL,
  `attempt` tinyint(3) unsigned NOT NULL,
  `outcome` varchar(12) NOT NULL,
  `code` varchar(40) DEFAULT NULL,
  `detail` varchar(400) DEFAULT NULL,
  `scheduled` tinyint(1) NOT NULL DEFAULT 0,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `gtm_outreach_attempts_message_idx` (`sub_institute_id`,`message_id`)
) ENGINE=InnoDB AUTO_INCREMENT=145 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ai_report_deliveries
CREATE TABLE `ai_report_deliveries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `report_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `sent_by` bigint(20) unsigned DEFAULT NULL,
  `recipient_user_id` bigint(20) unsigned DEFAULT NULL,
  `recipient_email` varchar(190) NOT NULL,
  `recipient_name` varchar(190) DEFAULT NULL,
  `channel` varchar(20) NOT NULL DEFAULT 'email',
  `status` varchar(12) NOT NULL DEFAULT 'queued',
  `error` text DEFAULT NULL,
  `provider_message_id` varchar(190) DEFAULT NULL,
  `delivery_status` varchar(20) DEFAULT NULL,
  `delivered_at` timestamp NULL DEFAULT NULL,
  `delivery_error` text DEFAULT NULL,
  `note` varchar(500) DEFAULT NULL,
  `dedupe_key` varchar(64) DEFAULT NULL,
  `sent_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ai_report_deliveries_dedupe_key_unique` (`dedupe_key`),
  KEY `ai_rd_report_tenant` (`report_id`,`sub_institute_id`),
  KEY `ai_report_deliveries_report_id_index` (`report_id`),
  KEY `ai_report_deliveries_sub_institute_id_index` (`sub_institute_id`),
  KEY `ai_report_deliveries_recipient_user_id_index` (`recipient_user_id`),
  KEY `ai_report_deliveries_provider_message_id_index` (`provider_message_id`)
) ENGINE=InnoDB AUTO_INCREMENT=60 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- report_schedules
CREATE TABLE `report_schedules` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `report_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `frequency` varchar(20) NOT NULL,
  `day_of_week` tinyint(3) unsigned DEFAULT NULL,
  `day_of_month` tinyint(3) unsigned DEFAULT NULL,
  `time_of_day` time NOT NULL DEFAULT '07:00:00',
  `recipients` text NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_sent_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `report_schedules_report_id_foreign` (`report_id`),
  KEY `report_schedules_is_active_frequency_index` (`is_active`,`frequency`),
  KEY `report_schedules_sub_institute_id_index` (`sub_institute_id`),
  CONSTRAINT `report_schedules_report_id_foreign` FOREIGN KEY (`report_id`) REFERENCES `reports` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_notification
CREATE TABLE `g2g_notification` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL COMMENT 'FK -> tbluser.id. NOT `users`, which exists, holds ~14 rows and is not the employee table.',
  `event_id` bigint(20) unsigned DEFAULT NULL COMMENT 'FK -> g2g_event.id (append-only event store).',
  `event_type` varchar(96) NOT NULL,
  `channel` varchar(16) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `action_url` varchar(255) DEFAULT NULL,
  `recipient_reason` varchar(64) NOT NULL COMMENT 'WHY this person - the named-consumer test, recorded per row',
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_notif_once` (`event_id`,`user_id`,`channel`),
  KEY `g2g_notif_inbox` (`sub_institute_id`,`user_id`,`read_at`)
) ENGINE=InnoDB AUTO_INCREMENT=769 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_notification_template
CREATE TABLE `g2g_notification_template` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_type` varchar(96) NOT NULL,
  `channel` varchar(16) NOT NULL,
  `locale` varchar(10) NOT NULL DEFAULT 'en',
  `subject` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `action_path` varchar(255) DEFAULT NULL COMMENT 'frontend path the recipient acts on; NULL means there is nowhere to go',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_tpl_unique` (`event_type`,`channel`,`locale`)
) ENGINE=InnoDB AUTO_INCREMENT=38 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- task_management_notifications
CREATE TABLE `task_management_notifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `task_id` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(50) NOT NULL,
  `title` varchar(191) NOT NULL,
  `body` text DEFAULT NULL,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY (`id`),
  KEY `tm_notifications_user_tenant_read_idx` (`user_id`,`sub_institute_id`,`read_at`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- user_preferences
CREATE TABLE `user_preferences` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `device_id` varchar(40) NOT NULL DEFAULT '',
  `sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  `pref_key` varchar(96) NOT NULL,
  `pref_value` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_preferences_user_device_key_unique` (`user_id`,`device_id`,`pref_key`),
  KEY `user_preferences_tenant_idx` (`sub_institute_id`),
  CONSTRAINT `user_preferences_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB AUTO_INCREMENT=325 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tenant_setting
CREATE TABLE `tenant_setting` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `setting_key` varchar(96) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tenant_setting` (`sub_institute_id`,`setting_key`),
  KEY `tenant_setting_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- school_setup
CREATE TABLE `school_setup` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `SchoolName` varchar(191) NOT NULL,
  `ShortCode` varchar(191) DEFAULT NULL,
  `ContactPerson` varchar(191) DEFAULT NULL,
  `Mobile` varchar(191) DEFAULT NULL,
  `Email` varchar(191) DEFAULT NULL,
  `ReceiptHeader` varchar(191) DEFAULT NULL,
  `ReceiptAddress` varchar(191) DEFAULT NULL,
  `FeeEmail` varchar(191) DEFAULT NULL,
  `ReceiptContact` varchar(191) DEFAULT NULL,
  `SortOrder` int(11) DEFAULT 0,
  `Logo` varchar(191) DEFAULT NULL,
  `client_id` bigint(20) unsigned DEFAULT NULL,
  `is_lms` char(1) DEFAULT 'N',
  `cheque_return_charges` int(11) DEFAULT NULL,
  `syear` varchar(191) DEFAULT NULL,
  `expire_date` date DEFAULT NULL,
  `outbound_email_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `given_space_mb` int(11) DEFAULT NULL,
  `institute_type` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `parent_sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `school_setup_shortcode_index` (`ShortCode`),
  KEY `school_setup_mobile_index` (`Mobile`),
  KEY `school_setup_email_index` (`Email`),
  KEY `school_setup_sortorder_index` (`SortOrder`),
  KEY `school_setup_client_id_index` (`client_id`),
  KEY `school_setup_is_lms_index` (`is_lms`),
  KEY `school_setup_syear_index` (`syear`),
  KEY `school_setup_expire_date_index` (`expire_date`),
  KEY `school_setup_parent_sub_institute_idx` (`parent_sub_institute_id`),
  CONSTRAINT `school_setup_client_id_foreign` FOREIGN KEY (`client_id`) REFERENCES `tblclient` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=99203 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- signup_otp
CREATE TABLE `signup_otp` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(191) NOT NULL,
  `otp` varchar(191) NOT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `is_verified` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- password_reset_tokens
CREATE TABLE `password_reset_tokens` (
  `email` varchar(191) NOT NULL,
  `token` varchar(191) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- jobs
CREATE TABLE `jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(191) NOT NULL,
  `payload` longtext NOT NULL,
  `attempts` tinyint(3) unsigned NOT NULL,
  `reserved_at` int(10) unsigned DEFAULT NULL,
  `available_at` int(10) unsigned NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- failed_jobs
CREATE TABLE `failed_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(191) NOT NULL,
  `connection` text NOT NULL,
  `queue` text NOT NULL,
  `payload` longtext NOT NULL,
  `exception` longtext NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_event
CREATE TABLE `g2g_event` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_uuid` char(36) NOT NULL,
  `type` varchar(96) NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `entity_type` varchar(64) NOT NULL,
  `entity_id` bigint(20) unsigned DEFAULT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL COMMENT 'FK -> tbluser.id (the person who acted). NOT `users`.',
  `acting_for_id` bigint(20) unsigned DEFAULT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`payload`)),
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `correlation_id` char(36) DEFAULT NULL,
  `causation_id` char(36) DEFAULT NULL,
  `idempotency_key` varchar(191) DEFAULT NULL,
  `occurred_at` datetime(3) NOT NULL,
  `recorded_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_event_uuid` (`event_uuid`),
  UNIQUE KEY `uq_event_idem` (`sub_institute_id`,`idempotency_key`),
  KEY `idx_event_tenant_time` (`sub_institute_id`,`occurred_at`),
  KEY `idx_event_type` (`type`,`occurred_at`),
  KEY `idx_event_entity` (`entity_type`,`entity_id`)
) ENGINE=InnoDB AUTO_INCREMENT=11762 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_event_delivery
CREATE TABLE `g2g_event_delivery` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` bigint(20) unsigned NOT NULL COMMENT 'FK -> g2g_event.id (append-only event store).',
  `consumer` varchar(96) NOT NULL,
  `status` enum('pending','done','failed','skipped') NOT NULL DEFAULT 'pending',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_error` text DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_delivery` (`event_id`,`consumer`),
  KEY `idx_delivery_pending` (`status`,`consumer`)
) ENGINE=InnoDB AUTO_INCREMENT=6608 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_platform_task_runs
CREATE TABLE `g2g_platform_task_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `task_key` varchar(191) NOT NULL,
  `sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  `started_at` datetime(3) NOT NULL,
  `finished_at` datetime(3) DEFAULT NULL,
  `status` varchar(16) DEFAULT NULL,
  `exit_code` int(11) DEFAULT NULL,
  `duration_ms` int(10) unsigned DEFAULT NULL,
  `output_head` text DEFAULT NULL,
  `host` varchar(191) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `g2g_ptr_task_time_idx` (`task_key`,`started_at`),
  KEY `g2g_ptr_status_time_idx` (`status`,`started_at`)
) ENGINE=InnoDB AUTO_INCREMENT=243 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tblmenumaster_g2g
CREATE TABLE `tblmenumaster_g2g` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `menu_name` varchar(191) NOT NULL,
  `parent_id` bigint(20) unsigned DEFAULT 0,
  `level` int(11) DEFAULT 1,
  `page_type` enum('blade','page','link') DEFAULT NULL,
  `access_link` varchar(191) DEFAULT NULL,
  `icon` varchar(191) DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 1,
  `sub_institute_id` text DEFAULT NULL,
  `menu_type` varchar(191) DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tblmenumaster_parent_id_index` (`parent_id`),
  KEY `tblmenumaster_access_link_index` (`access_link`),
  KEY `tblmenumaster_status_index` (`status`),
  KEY `tblmenumaster_menu_type_index` (`menu_type`)
) ENGINE=InnoDB AUTO_INCREMENT=512 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tblgroupwise_rights_g2g
CREATE TABLE `tblgroupwise_rights_g2g` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `menu_id` bigint(20) unsigned NOT NULL,
  `profile_id` bigint(20) unsigned NOT NULL,
  `can_view` tinyint(1) NOT NULL DEFAULT 0,
  `can_add` tinyint(1) NOT NULL DEFAULT 0,
  `can_edit` tinyint(1) NOT NULL DEFAULT 0,
  `can_delete` tinyint(1) NOT NULL DEFAULT 0,
  `dashboard_right` tinyint(1) NOT NULL DEFAULT 0,
  `is_mobile` tinyint(1) NOT NULL DEFAULT 0,
  `sub_institute_id` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `right_view` enum('allow','deny') DEFAULT NULL,
  `right_add` enum('allow','deny') DEFAULT NULL,
  `right_edit` enum('allow','deny') DEFAULT NULL,
  `right_delete` enum('allow','deny') DEFAULT NULL,
  `right_dashboard` enum('allow','deny') DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tblgroupwise_rights_g2g_menu_id_index` (`menu_id`),
  KEY `tblgroupwise_rights_g2g_profile_id_index` (`profile_id`)
) ENGINE=InnoDB AUTO_INCREMENT=16294 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tbluserprofilemaster
CREATE TABLE `tbluserprofilemaster` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` bigint(20) DEFAULT NULL,
  `name` varchar(191) DEFAULT NULL,
  `description` varchar(191) DEFAULT NULL,
  `sort_order` int(11) DEFAULT NULL,
  `status` int(11) DEFAULT NULL,
  `sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  `client_id` bigint(20) unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `role_key` varchar(50) DEFAULT NULL,
  `data_scope` enum('self','team','department','organization') DEFAULT NULL,
  `is_system` tinyint(1) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tbluserprofilemaster_parent_id_index` (`parent_id`),
  KEY `tbluserprofilemaster_status_index` (`status`),
  KEY `tbluserprofilemaster_sub_institute_id_index` (`sub_institute_id`),
  KEY `tbluserprofilemaster_client_id_index` (`client_id`),
  CONSTRAINT `tbluserprofilemaster_client_id_foreign` FOREIGN KEY (`client_id`) REFERENCES `tblclient` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `tbluserprofilemaster_sub_institute_id_foreign` FOREIGN KEY (`sub_institute_id`) REFERENCES `school_setup` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB AUTO_INCREMENT=162 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_automation
CREATE TABLE `g2g_automation` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `name` varchar(160) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `module` varchar(24) NOT NULL DEFAULT 'platform',
  `scope_type` varchar(12) NOT NULL DEFAULT 'tenant',
  `scope_ref` bigint(20) unsigned NOT NULL DEFAULT 0,
  `owner_user_id` bigint(20) unsigned NOT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'draft',
  `trigger_kind` varchar(10) NOT NULL,
  `trigger_event` varchar(96) DEFAULT NULL,
  `current_version_id` bigint(20) unsigned DEFAULT NULL,
  `draft_definition` longtext DEFAULT NULL,
  `activated_at` datetime(3) DEFAULT NULL,
  `paused_reason` varchar(255) DEFAULT NULL,
  `template_key` varchar(64) DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ga_tenant_status` (`sub_institute_id`,`status`),
  KEY `ga_tenant_module` (`sub_institute_id`,`module`),
  KEY `ga_tenant_owner` (`sub_institute_id`,`owner_user_id`),
  KEY `ga_trigger` (`trigger_kind`,`status`,`trigger_event`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_automation_run
CREATE TABLE `g2g_automation_run` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `automation_id` bigint(20) unsigned NOT NULL,
  `version_id` bigint(20) unsigned NOT NULL,
  `trigger_kind` varchar(10) NOT NULL,
  `dedupe_key` varchar(120) NOT NULL,
  `scheduled_for` datetime DEFAULT NULL,
  `event_id` bigint(20) unsigned DEFAULT NULL,
  `subject_user_id` bigint(20) unsigned DEFAULT NULL,
  `requested_by` bigint(20) unsigned DEFAULT NULL,
  `run_as_user_id` bigint(20) unsigned NOT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'queued',
  `reason` varchar(255) DEFAULT NULL,
  `attempt` int(10) unsigned NOT NULL DEFAULT 0,
  `reaped` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `manual_retries` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `not_before` datetime DEFAULT NULL,
  `wake_at` datetime DEFAULT NULL,
  `claimed_by` varchar(120) DEFAULT NULL,
  `claimed_at` datetime(3) DEFAULT NULL,
  `lease_expires_at` datetime DEFAULT NULL,
  `context` longtext DEFAULT NULL,
  `summary` varchar(500) DEFAULT NULL,
  `records_affected` int(10) unsigned NOT NULL DEFAULT 0,
  `started_at` datetime(3) DEFAULT NULL,
  `finished_at` datetime(3) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gar_dedupe` (`sub_institute_id`,`automation_id`,`dedupe_key`),
  KEY `gar_queue` (`status`,`not_before`),
  KEY `gar_wake` (`status`,`wake_at`),
  KEY `gar_lease` (`status`,`lease_expires_at`),
  KEY `gar_automation` (`sub_institute_id`,`automation_id`,`created_at`),
  KEY `gar_tenant_time` (`sub_institute_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_automation_heartbeat
CREATE TABLE `g2g_automation_heartbeat` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `host` varchar(120) NOT NULL,
  `last_tick_at` datetime(3) NOT NULL,
  `last_ok_at` datetime(3) DEFAULT NULL,
  `ticks` bigint(20) unsigned NOT NULL DEFAULT 0,
  `last_duration_ms` int(10) unsigned NOT NULL DEFAULT 0,
  `last_summary` varchar(500) DEFAULT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gah_host` (`host`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_message
CREATE TABLE `g2g_comm_message` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `idempotency_key` char(40) NOT NULL,
  `source` varchar(12) NOT NULL DEFAULT 'communicator',
  `type_key` varchar(96) NOT NULL DEFAULT '',
  `module` varchar(24) NOT NULL DEFAULT '',
  `channel` varchar(12) NOT NULL,
  `account_key` varchar(64) DEFAULT NULL,
  `recipient_user_id` bigint(20) unsigned DEFAULT NULL,
  `to_address` varchar(191) DEFAULT NULL,
  `to_name` varchar(120) DEFAULT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `body` longtext DEFAULT NULL,
  `template_ref` varchar(40) DEFAULT NULL,
  `variables` text DEFAULT NULL,
  `state` varchar(12) NOT NULL,
  `reason_code` varchar(40) DEFAULT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `why` text DEFAULT NULL,
  `provider_message_id` varchar(191) DEFAULT NULL,
  `attempt` smallint(5) unsigned NOT NULL DEFAULT 0,
  `not_before` datetime DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `claimed_by` varchar(80) DEFAULT NULL,
  `lease_expires_at` datetime DEFAULT NULL,
  `requested_by` bigint(20) unsigned DEFAULT NULL,
  `run_ref` varchar(60) DEFAULT NULL,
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

-- g2g_comm_event
CREATE TABLE `g2g_comm_event` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `message_id` bigint(20) unsigned NOT NULL,
  `event_key` varchar(191) NOT NULL,
  `state` varchar(12) NOT NULL,
  `source` varchar(12) NOT NULL,
  `detail` varchar(500) DEFAULT NULL,
  `at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_evt_once` (`message_id`,`event_key`),
  KEY `g2g_comm_evt_msg_at` (`message_id`,`at`),
  KEY `g2g_comm_evt_tenant` (`sub_institute_id`,`at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_heartbeat
CREATE TABLE `g2g_comm_heartbeat` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `host` varchar(120) NOT NULL,
  `last_tick_at` datetime(3) DEFAULT NULL,
  `last_ok_at` datetime(3) DEFAULT NULL,
  `ticks` bigint(20) unsigned NOT NULL DEFAULT 0,
  `last_duration_ms` int(10) unsigned NOT NULL DEFAULT 0,
  `last_summary` varchar(500) DEFAULT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_hb_host` (`host`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_template
CREATE TABLE `g2g_comm_template` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `type_key` varchar(96) NOT NULL,
  `channel` varchar(12) NOT NULL,
  `locale` varchar(10) NOT NULL DEFAULT 'en',
  `subject` varchar(255) DEFAULT NULL,
  `body` longtext DEFAULT NULL,
  `action_path` varchar(255) DEFAULT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'active',
  `dlt_entity_id` varchar(40) DEFAULT NULL,
  `dlt_header` varchar(20) DEFAULT NULL,
  `dlt_template_id` varchar(40) DEFAULT NULL,
  `wa_template_name` varchar(80) DEFAULT NULL,
  `wa_category` varchar(16) DEFAULT NULL,
  `wa_language` varchar(10) DEFAULT NULL,
  `wa_approval` varchar(12) DEFAULT NULL,
  `wa_params` varchar(500) DEFAULT NULL,
  `version` int(10) unsigned NOT NULL DEFAULT 1,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_tpl_once` (`sub_institute_id`,`type_key`,`channel`,`locale`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_account
CREATE TABLE `g2g_comm_account` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `channel` varchar(12) NOT NULL,
  `driver` varchar(24) NOT NULL,
  `owner_kind` varchar(12) NOT NULL,
  `owner_ref` varchar(40) NOT NULL DEFAULT '',
  `label` varchar(120) NOT NULL,
  `identity` varchar(191) NOT NULL DEFAULT '',
  `credentials` longtext DEFAULT NULL,
  `state` varchar(16) NOT NULL DEFAULT 'connected',
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `g2g_comm_acc_owner` (`sub_institute_id`,`channel`,`owner_kind`,`owner_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_comm_account_health
CREATE TABLE `g2g_comm_account_health` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `account_key` varchar(64) NOT NULL,
  `last_ok_at` datetime DEFAULT NULL,
  `last_error_at` datetime DEFAULT NULL,
  `last_tested_at` datetime DEFAULT NULL,
  `last_error` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_health_once` (`sub_institute_id`,`account_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

