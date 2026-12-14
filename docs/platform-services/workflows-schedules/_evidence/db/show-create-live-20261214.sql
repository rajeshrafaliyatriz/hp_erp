-- g2g_automation (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_automation` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `name` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `module` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'platform',
  `scope_type` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'tenant',
  `scope_ref` bigint(20) unsigned NOT NULL DEFAULT '0',
  `owner_user_id` bigint(20) unsigned NOT NULL,
  `status` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `trigger_kind` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `trigger_event` varchar(96) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `current_version_id` bigint(20) unsigned DEFAULT NULL,
  `draft_definition` longtext COLLATE utf8mb4_unicode_ci,
  `activated_at` datetime(3) DEFAULT NULL,
  `paused_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `template_key` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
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

-- g2g_automation_version (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_automation_version` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `automation_id` bigint(20) unsigned NOT NULL,
  `version_no` int(10) unsigned NOT NULL,
  `definition` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `summary` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `published_by` bigint(20) unsigned DEFAULT NULL,
  `published_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gav_tenant_automation_version` (`sub_institute_id`,`automation_id`,`version_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_automation_schedule (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_automation_schedule` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `automation_id` bigint(20) unsigned NOT NULL,
  `rule` varchar(1000) COLLATE utf8mb4_unicode_ci NOT NULL,
  `timezone` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `next_fire_at` datetime DEFAULT NULL,
  `last_fire_at` datetime DEFAULT NULL,
  `end_at` datetime DEFAULT NULL,
  `fired_count` int(10) unsigned NOT NULL DEFAULT '0',
  `overlap_policy` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'skip',
  `misfire_policy` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'fire_once',
  `misfire_grace_min` int(10) unsigned NOT NULL DEFAULT '60',
  `active` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gas_tenant_automation` (`sub_institute_id`,`automation_id`),
  KEY `gas_due` (`active`,`next_fire_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_automation_run (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_automation_run` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `automation_id` bigint(20) unsigned NOT NULL,
  `version_id` bigint(20) unsigned NOT NULL,
  `trigger_kind` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dedupe_key` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scheduled_for` datetime DEFAULT NULL,
  `event_id` bigint(20) unsigned DEFAULT NULL,
  `subject_user_id` bigint(20) unsigned DEFAULT NULL,
  `requested_by` bigint(20) unsigned DEFAULT NULL,
  `run_as_user_id` bigint(20) unsigned NOT NULL,
  `status` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued',
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `attempt` int(10) unsigned NOT NULL DEFAULT '0',
  `reaped` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `manual_retries` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `not_before` datetime DEFAULT NULL,
  `wake_at` datetime DEFAULT NULL,
  `claimed_by` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `claimed_at` datetime(3) DEFAULT NULL,
  `lease_expires_at` datetime DEFAULT NULL,
  `context` longtext COLLATE utf8mb4_unicode_ci,
  `summary` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `records_affected` int(10) unsigned NOT NULL DEFAULT '0',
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

-- g2g_automation_run_step (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_automation_run_step` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `run_id` bigint(20) unsigned NOT NULL,
  `step_key` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `step_type` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL,
  `position` smallint(5) unsigned NOT NULL DEFAULT '0',
  `status` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `attempt` int(10) unsigned NOT NULL DEFAULT '0',
  `next_attempt_at` datetime DEFAULT NULL,
  `idempotency_key` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `records_affected` int(10) unsigned NOT NULL DEFAULT '0',
  `result` varchar(1000) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `error` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `started_at` datetime(3) DEFAULT NULL,
  `finished_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gars_run_step` (`run_id`,`step_key`),
  KEY `gars_retry` (`status`,`next_attempt_at`),
  KEY `gars_tenant_run` (`sub_institute_id`,`run_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_automation_heartbeat (live, 10.1.48-MariaDB)
CREATE TABLE `g2g_automation_heartbeat` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `host` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `last_tick_at` datetime(3) NOT NULL,
  `last_ok_at` datetime(3) DEFAULT NULL,
  `ticks` bigint(20) unsigned NOT NULL DEFAULT '0',
  `last_duration_ms` int(10) unsigned NOT NULL DEFAULT '0',
  `last_summary` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `last_error` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gah_host` (`host`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

