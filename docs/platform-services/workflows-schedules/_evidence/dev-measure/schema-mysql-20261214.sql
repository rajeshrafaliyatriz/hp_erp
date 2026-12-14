-- SHOW CREATE TABLE as host mysql really has it, 2026-12-14T10:20:45+00:00
-- tables absent on this host are listed as comments

CREATE TABLE `g2g_platform_workflows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `flow_key` varchar(191) NOT NULL,
  `module` varchar(64) NOT NULL,
  `component` varchar(128) NOT NULL,
  `name` varchar(191) NOT NULL,
  `description` text DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `condition` varchar(255) NOT NULL DEFAULT '',
  `steps` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`steps`)),
  `on_reject` varchar(32) NOT NULL DEFAULT 'return_to_requester',
  `notify_requester` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` varchar(191) DEFAULT NULL,
  `updated_by` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `g2g_pw_tenant_flow_idx` (`sub_institute_id`,`flow_key`),
  KEY `g2g_pw_tenant_module_idx` (`sub_institute_id`,`module`),
  KEY `g2g_pw_tenant_status_idx` (`sub_institute_id`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=23 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `g2g_platform_workflow_versions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workflow_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `flow_key` varchar(191) NOT NULL,
  `snapshot` longtext NOT NULL,
  `changed_by` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `g2g_pwv_workflow_time_idx` (`workflow_id`,`created_at`),
  KEY `g2g_pwv_tenant_flow_idx` (`sub_institute_id`,`flow_key`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `g2g_platform_approval_steps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `flow_key` varchar(100) NOT NULL,
  `subject_type` varchar(60) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `step_order` tinyint(3) unsigned NOT NULL,
  `approver_role` varchar(40) NOT NULL,
  `approver_user_id` bigint(20) unsigned DEFAULT NULL,
  `approver_user_name` varchar(191) DEFAULT NULL,
  `step_name` varchar(120) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'waiting',
  `decision` varchar(20) DEFAULT NULL,
  `approver_id` bigint(20) unsigned DEFAULT NULL,
  `approver_name` varchar(191) DEFAULT NULL,
  `comment` varchar(255) DEFAULT NULL,
  `auto_decided_reason` varchar(191) DEFAULT NULL,
  `decided_at` timestamp NULL DEFAULT NULL,
  `pending_since` timestamp NULL DEFAULT NULL,
  `escalated_at` timestamp NULL DEFAULT NULL,
  `escalated_to` varchar(40) DEFAULT NULL,
  `reminded_at` timestamp NULL DEFAULT NULL,
  `sla_hours` smallint(5) unsigned DEFAULT NULL,
  `on_breach` varchar(20) DEFAULT NULL,
  `require_comment` tinyint(1) NOT NULL DEFAULT 0,
  `source` varchar(20) NOT NULL DEFAULT 'platform',
  `workflow_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_platform_approval_steps_subject_step_unique` (`subject_type`,`subject_id`,`step_order`),
  KEY `g2g_platform_approval_steps_subject_index` (`subject_type`,`subject_id`),
  KEY `g2g_platform_approval_steps_queue_index` (`sub_institute_id`,`flow_key`,`status`),
  KEY `g2g_platform_approval_steps_escalation_index` (`status`,`sla_hours`,`pending_since`)
) ENGINE=InnoDB AUTO_INCREMENT=21 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `g2g_platform_scheduled_tasks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `task_key` varchar(191) NOT NULL,
  `minute` varchar(64) NOT NULL DEFAULT '0',
  `hour` varchar(64) NOT NULL DEFAULT '0',
  `day` varchar(64) NOT NULL DEFAULT '*',
  `month` varchar(64) NOT NULL DEFAULT '*',
  `day_of_week` varchar(64) NOT NULL DEFAULT '*',
  `disabled` tinyint(1) NOT NULL DEFAULT 0,
  `updated_by` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_pst_tenant_task_unique` (`sub_institute_id`,`task_key`),
  KEY `g2g_pst_task_disabled_idx` (`task_key`,`disabled`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE `gtm_workflows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `name` varchar(191) NOT NULL,
  `description` text DEFAULT NULL,
  `trigger_event` varchar(60) NOT NULL,
  `conditions` longtext DEFAULT NULL,
  `actions` longtext NOT NULL,
  `requires_approval` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(10) NOT NULL DEFAULT 'draft',
  `max_runs_per_day` smallint(5) unsigned NOT NULL DEFAULT 100,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `activated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `gtm_workflows_tenant_status_trigger_idx` (`sub_institute_id`,`status`,`trigger_event`)
) ENGINE=InnoDB AUTO_INCREMENT=801 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `gtm_workflow_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `workflow_id` bigint(20) unsigned NOT NULL,
  `event_id` bigint(20) unsigned NOT NULL,
  `event_type` varchar(60) NOT NULL,
  `entity_type` varchar(40) DEFAULT NULL,
  `entity_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(16) NOT NULL,
  `context` longtext DEFAULT NULL,
  `error` text DEFAULT NULL,
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `next_attempt_at` timestamp NULL DEFAULT NULL,
  `decided_by` bigint(20) unsigned DEFAULT NULL,
  `decided_at` timestamp NULL DEFAULT NULL,
  `decision_note` varchar(500) DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `finished_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gtm_workflow_runs_idempotent` (`workflow_id`,`event_id`),
  KEY `gtm_workflow_runs_tenant_status_idx` (`sub_institute_id`,`status`),
  KEY `gtm_workflow_runs_due_idx` (`status`,`next_attempt_at`)
) ENGINE=InnoDB AUTO_INCREMENT=1100 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `gtm_workflow_run_steps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `run_id` bigint(20) unsigned NOT NULL,
  `step` tinyint(3) unsigned NOT NULL,
  `action` varchar(40) NOT NULL,
  `status` varchar(12) NOT NULL,
  `result` longtext DEFAULT NULL,
  `error` text DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `finished_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gtm_workflow_run_steps_unique` (`run_id`,`step`)
) ENGINE=InnoDB AUTO_INCREMENT=1491 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `gtm_system_state` (
  `state_key` varchar(64) NOT NULL,
  `value` text DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`state_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE `g2g_audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` bigint(20) unsigned NOT NULL COMMENT 'FK -> g2g_event.id (append-only event store).',
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `type` varchar(96) NOT NULL,
  `entity_type` varchar(64) NOT NULL,
  `entity_id` bigint(20) unsigned DEFAULT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL COMMENT 'FK -> tbluser.id (the person who acted). NOT `users`.',
  `acting_for_id` bigint(20) unsigned DEFAULT NULL,
  `detail` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`detail`)),
  `occurred_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_audit_event` (`event_id`),
  KEY `idx_audit_tenant_time` (`sub_institute_id`,`occurred_at`),
  KEY `idx_audit_entity` (`entity_type`,`entity_id`),
  KEY `idx_audit_actor` (`actor_id`,`occurred_at`)
) ENGINE=InnoDB AUTO_INCREMENT=3693 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE `job_batches` (
  `id` varchar(191) NOT NULL,
  `name` varchar(191) NOT NULL,
  `total_jobs` int(11) NOT NULL,
  `pending_jobs` int(11) NOT NULL,
  `failed_jobs` int(11) NOT NULL,
  `failed_job_ids` longtext NOT NULL,
  `options` mediumtext DEFAULT NULL,
  `cancelled_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `finished_at` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cache_locks` (
  `key` varchar(191) NOT NULL,
  `owner` varchar(191) NOT NULL,
  `expiration` int(11) NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `g2g_process` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `name` varchar(191) NOT NULL,
  `module` varchar(64) NOT NULL,
  `source_text` longtext NOT NULL,
  `spec` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`spec`)),
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `created_by` varchar(191) DEFAULT NULL,
  `updated_by` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `g2g_process_tenant_module_idx` (`sub_institute_id`,`module`),
  KEY `g2g_process_tenant_status_idx` (`sub_institute_id`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `g2g_process_task` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `process_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `task_id` bigint(20) unsigned NOT NULL,
  `task_ref` varchar(64) NOT NULL,
  `title` varchar(255) NOT NULL,
  `assignee_id` bigint(20) unsigned DEFAULT NULL,
  `idempotency_key` varchar(100) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_process_task_unique` (`process_id`,`task_ref`),
  KEY `g2g_process_task_tenant_idx` (`sub_institute_id`,`process_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `g2g_process_version` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `process_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `source_text` longtext NOT NULL,
  `spec` longtext NOT NULL,
  `changed_by` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `g2g_pv_process_time_idx` (`process_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `department_processes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `department_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `name` varchar(191) NOT NULL,
  `code` varchar(50) DEFAULT NULL,
  `category` varchar(100) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `status` enum('draft','active','archived') NOT NULL DEFAULT 'draft',
  `current_version` int(10) unsigned NOT NULL DEFAULT 0,
  `trigger_type` enum('manual','event','scheduled') NOT NULL DEFAULT 'manual',
  `trigger_config` longtext DEFAULT NULL,
  `canvas_meta` longtext DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `deleted_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `department_processes_tenant_dept_index` (`sub_institute_id`,`department_id`,`deleted_at`),
  KEY `department_processes_department_id_index` (`department_id`),
  KEY `department_processes_sub_institute_id_index` (`sub_institute_id`),
  KEY `department_processes_category_index` (`category`),
  KEY `department_processes_created_by_index` (`created_by`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `department_process_steps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `process_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `node_key` varchar(36) NOT NULL,
  `step_type` varchar(30) NOT NULL,
  `title` varchar(191) NOT NULL,
  `description` text DEFAULT NULL,
  `assignee_type` varchar(30) DEFAULT NULL,
  `assignee_value` varchar(191) DEFAULT NULL,
  `sla_value` int(10) unsigned DEFAULT NULL,
  `sla_unit` varchar(10) DEFAULT NULL,
  `linked_sop_id` bigint(20) unsigned DEFAULT NULL,
  `linked_policy_id` bigint(20) unsigned DEFAULT NULL,
  `linked_rule_id` bigint(20) unsigned DEFAULT NULL,
  `config` longtext DEFAULT NULL,
  `position_x` decimal(10,2) NOT NULL DEFAULT 0.00,
  `position_y` decimal(10,2) NOT NULL DEFAULT 0.00,
  `is_required` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `department_process_steps_process_node_unique` (`process_id`,`node_key`),
  KEY `department_process_steps_process_id_index` (`process_id`),
  KEY `department_process_steps_sub_institute_id_index` (`sub_institute_id`),
  KEY `department_process_steps_linked_sop_id_index` (`linked_sop_id`),
  KEY `department_process_steps_linked_policy_id_index` (`linked_policy_id`),
  KEY `department_process_steps_linked_rule_id_index` (`linked_rule_id`)
) ENGINE=InnoDB AUTO_INCREMENT=29 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `department_process_edges` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `process_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `source_node_key` varchar(36) NOT NULL,
  `target_node_key` varchar(36) NOT NULL,
  `label` varchar(100) DEFAULT NULL,
  `condition` longtext DEFAULT NULL,
  `order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `department_process_edges_process_id_index` (`process_id`),
  KEY `department_process_edges_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=24 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `department_process_versions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `process_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `version_number` int(10) unsigned NOT NULL,
  `snapshot` longtext NOT NULL,
  `diff_summary` longtext DEFAULT NULL,
  `published_by` bigint(20) unsigned DEFAULT NULL,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `department_process_versions_process_version_unique` (`process_id`,`version_number`),
  KEY `department_process_versions_process_id_index` (`process_id`),
  KEY `department_process_versions_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `department_process_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `process_id` bigint(20) unsigned NOT NULL,
  `process_version` int(10) unsigned NOT NULL,
  `department_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `subject_type` varchar(60) DEFAULT NULL,
  `subject_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(191) DEFAULT NULL,
  `status` enum('running','completed','cancelled') NOT NULL DEFAULT 'running',
  `current_step_node_keys` longtext DEFAULT NULL,
  `context` longtext DEFAULT NULL,
  `started_by` bigint(20) unsigned DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `department_process_runs_tenant_dept_status_index` (`sub_institute_id`,`department_id`,`status`),
  KEY `department_process_runs_process_id_index` (`process_id`),
  KEY `department_process_runs_department_id_index` (`department_id`),
  KEY `department_process_runs_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `department_process_run_steps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `step_node_key` varchar(36) NOT NULL,
  `step_title_snapshot` varchar(191) NOT NULL,
  `step_type_snapshot` varchar(30) NOT NULL,
  `assignee_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` enum('pending','in_progress','completed','skipped','cancelled') NOT NULL DEFAULT 'pending',
  `task_id` bigint(20) unsigned DEFAULT NULL,
  `due_at` timestamp NULL DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `completed_by` bigint(20) unsigned DEFAULT NULL,
  `outcome` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `department_process_run_steps_run_node_unique` (`run_id`,`step_node_key`),
  KEY `department_process_run_steps_run_id_index` (`run_id`),
  KEY `department_process_run_steps_sub_institute_id_index` (`sub_institute_id`),
  KEY `department_process_run_steps_assignee_user_id_index` (`assignee_user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `department_process_run_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `run_step_id` bigint(20) unsigned DEFAULT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `event_type` varchar(60) NOT NULL,
  `actor_user_id` bigint(20) unsigned DEFAULT NULL,
  `payload` longtext DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `department_process_run_events_run_id_index` (`run_id`),
  KEY `department_process_run_events_run_step_id_index` (`run_step_id`),
  KEY `department_process_run_events_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `agentic_workflows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `name` varchar(191) NOT NULL,
  `description` text DEFAULT NULL,
  `mode` varchar(20) NOT NULL DEFAULT 'sequential',
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `deleted_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `agentic_workflows_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `agentic_workflow_steps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `workflow_id` bigint(20) unsigned NOT NULL,
  `agent_id` bigint(20) unsigned NOT NULL,
  `sequence` int(10) unsigned NOT NULL DEFAULT 1,
  `name` varchar(191) DEFAULT NULL,
  `instruction` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `agentic_workflow_steps_sub_institute_id_index` (`sub_institute_id`),
  KEY `agentic_workflow_steps_workflow_id_index` (`workflow_id`),
  KEY `agentic_workflow_steps_agent_id_index` (`agent_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `agentic_workflow_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `workflow_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'running',
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `agentic_workflow_runs_sub_institute_id_index` (`sub_institute_id`),
  KEY `agentic_workflow_runs_workflow_id_index` (`workflow_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `agentic_workflow_step_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `workflow_run_id` bigint(20) unsigned NOT NULL,
  `workflow_step_id` bigint(20) unsigned DEFAULT NULL,
  `agent_id` bigint(20) unsigned DEFAULT NULL,
  `run_id` bigint(20) unsigned DEFAULT NULL,
  `sequence` int(10) unsigned NOT NULL DEFAULT 1,
  `status` varchar(20) NOT NULL DEFAULT 'idle',
  `output` longtext DEFAULT NULL,
  `error` text DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `agentic_workflow_step_runs_sub_institute_id_index` (`sub_institute_id`),
  KEY `agentic_workflow_step_runs_workflow_run_id_index` (`workflow_run_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `talent_workflows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `name` varchar(191) NOT NULL,
  `module` varchar(50) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'Draft',
  `version` varchar(20) NOT NULL DEFAULT '1.0',
  `description` text DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `deleted_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `talent_workflows_sub_institute_id_index` (`sub_institute_id`),
  KEY `talent_workflows_module_index` (`module`),
  KEY `talent_workflows_status_index` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `talent_workflow_stages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workflow_id` bigint(20) unsigned NOT NULL,
  `step` int(10) unsigned NOT NULL,
  `label` varchar(191) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `talent_workflow_stages_workflow_id_index` (`workflow_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `talent_workflow_approvers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workflow_id` bigint(20) unsigned NOT NULL,
  `role` varchar(191) NOT NULL,
  `title` varchar(191) DEFAULT NULL,
  `approval_type` varchar(50) NOT NULL DEFAULT 'Mandatory',
  `escalation` varchar(50) DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `talent_workflow_approvers_workflow_id_index` (`workflow_id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hrms_leave_approval_steps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `leave_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `step_order` tinyint(3) unsigned NOT NULL,
  `approver_role` varchar(40) NOT NULL,
  `approver_user_id` bigint(20) unsigned DEFAULT NULL,
  `approver_user_name` varchar(191) DEFAULT NULL,
  `step_name` varchar(120) DEFAULT NULL,
  `sla_hours` smallint(5) unsigned DEFAULT NULL,
  `on_breach` varchar(20) DEFAULT NULL,
  `require_comment` tinyint(1) NOT NULL DEFAULT 0,
  `source` varchar(20) NOT NULL DEFAULT 'settings',
  `workflow_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'waiting',
  `decision` varchar(20) DEFAULT NULL,
  `approver_id` bigint(20) unsigned DEFAULT NULL,
  `approver_name` varchar(191) DEFAULT NULL,
  `comment` varchar(255) DEFAULT NULL,
  `decided_at` timestamp NULL DEFAULT NULL,
  `auto_decided_reason` varchar(191) DEFAULT NULL,
  `pending_since` timestamp NULL DEFAULT NULL,
  `escalated_at` timestamp NULL DEFAULT NULL,
  `escalated_to` varchar(40) DEFAULT NULL,
  `reminded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hrms_leave_approval_steps_leave_step_unique` (`leave_id`,`step_order`),
  KEY `hrms_leave_approval_steps_queue_index` (`sub_institute_id`,`status`,`approver_role`),
  KEY `hrms_leave_approval_steps_escalation_index` (`status`,`pending_since`),
  KEY `hrms_leave_steps_sla_index` (`status`,`sla_hours`,`pending_since`),
  CONSTRAINT `hrms_leave_approval_steps_leave_id_foreign` FOREIGN KEY (`leave_id`) REFERENCES `hrms_emp_leaves` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hrms_leave_workflow_settings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `reporting_manager_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `department_head_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `hr_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `multi_level_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `multi_level_count` tinyint(3) unsigned NOT NULL DEFAULT 2,
  `escalation_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `escalation_time` int(10) unsigned NOT NULL DEFAULT 24,
  `escalation_unit` enum('hours','days') NOT NULL DEFAULT 'hours',
  `escalate_to` enum('department-head','hr','admin') NOT NULL DEFAULT 'hr',
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hrms_leave_workflow_settings_institute_unique` (`sub_institute_id`),
  KEY `hrms_leave_workflow_settings_sub_institute_id_index` (`sub_institute_id`),
  KEY `hrms_leave_workflow_settings_created_by_index` (`created_by`),
  KEY `hrms_leave_workflow_settings_updated_by_index` (`updated_by`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `s_competency_approvals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `subject_type` varchar(30) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `subject_name` varchar(191) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `note` text DEFAULT NULL,
  `submitted_by` bigint(20) unsigned DEFAULT NULL,
  `submitted_by_name` varchar(191) DEFAULT NULL,
  `submitted_at` timestamp NULL DEFAULT NULL,
  `reviewer_id` bigint(20) unsigned DEFAULT NULL,
  `reviewer_name` varchar(191) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `s_competency_approvals_tenant_status_index` (`sub_institute_id`,`status`),
  KEY `s_competency_approvals_subject_index` (`subject_type`,`subject_id`),
  KEY `s_competency_approvals_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE `task_management_recurrences` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `task_id` bigint(20) unsigned NOT NULL,
  `frequency` varchar(20) NOT NULL,
  `interval` smallint(5) unsigned NOT NULL DEFAULT 1,
  `until` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `task_management_recurrences_task_id_unique` (`task_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `task_management_calendar_recurrences` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `syear` varchar(50) NOT NULL,
  `entry_type` varchar(10) NOT NULL,
  `entry_id` bigint(20) unsigned NOT NULL,
  `frequency` varchar(20) NOT NULL,
  `interval_count` smallint(5) unsigned NOT NULL DEFAULT 1,
  `until` date DEFAULT NULL,
  `materialized_through` date DEFAULT NULL,
  `created_by` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tm_cal_rec_entry_unique` (`entry_type`,`entry_id`),
  KEY `tm_cal_rec_tenant_idx` (`sub_institute_id`,`syear`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `task_management_calendar_reminders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `syear` varchar(50) NOT NULL,
  `entry_type` varchar(10) NOT NULL,
  `entry_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `minutes_before` int(10) unsigned NOT NULL,
  `channel` varchar(16) NOT NULL DEFAULT 'inapp',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tm_cal_rem_unique` (`entry_type`,`entry_id`,`user_id`),
  KEY `tm_cal_rem_tenant_idx` (`sub_institute_id`,`syear`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `task_management_calendar_reminder_deliveries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reminder_id` bigint(20) unsigned NOT NULL,
  `fire_at` datetime NOT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'pending',
  `fired_at` datetime DEFAULT NULL,
  `seen_at` datetime DEFAULT NULL,
  `snoozed_until` datetime DEFAULT NULL,
  `notification_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `tm_cal_remdel_due_idx` (`status`,`fire_at`),
  KEY `tm_cal_remdel_rem_fk` (`reminder_id`),
  CONSTRAINT `tm_cal_remdel_rem_fk` FOREIGN KEY (`reminder_id`) REFERENCES `task_management_calendar_reminders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `crm_automation_rules` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(191) NOT NULL,
  `description` text DEFAULT NULL,
  `trigger_module` varchar(30) NOT NULL,
  `trigger_event` varchar(50) NOT NULL,
  `trigger_conditions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`trigger_conditions`)),
  `actions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`actions`)),
  `is_active` tinyint(4) NOT NULL DEFAULT 1,
  `run_count` int(10) unsigned NOT NULL DEFAULT 0,
  `last_run_at` timestamp NULL DEFAULT NULL,
  `sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crm_automation_rules_sub_institute_id_index` (`sub_institute_id`),
  KEY `crm_automation_rules_trigger_module_index` (`trigger_module`),
  KEY `crm_automation_rules_is_active_index` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- ABSENT: g2g_automation
-- ABSENT: g2g_automation_version
-- ABSENT: g2g_automation_schedule
-- ABSENT: g2g_automation_run
-- ABSENT: g2g_automation_run_step
-- ABSENT: g2g_automation_heartbeat
