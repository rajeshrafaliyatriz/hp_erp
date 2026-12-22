-- g2g_process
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

-- g2g_process_task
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

-- g2g_process_version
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

-- department_processes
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
  `scope_type` varchar(20) NOT NULL DEFAULT 'department',
  `module_key` varchar(100) DEFAULT NULL,
  `submodule_key` varchar(150) DEFAULT NULL,
  `module_label` varchar(100) DEFAULT NULL,
  `submodule_label` varchar(100) DEFAULT NULL,
  `start_policy` varchar(20) NOT NULL DEFAULT 'everyone',
  `is_template` tinyint(1) NOT NULL DEFAULT 0,
  `legacy_ref` varchar(60) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dp_legacy_unique` (`sub_institute_id`,`legacy_ref`),
  KEY `department_processes_tenant_dept_index` (`sub_institute_id`,`department_id`,`deleted_at`),
  KEY `department_processes_department_id_index` (`department_id`),
  KEY `department_processes_sub_institute_id_index` (`sub_institute_id`),
  KEY `department_processes_category_index` (`category`),
  KEY `department_processes_created_by_index` (`created_by`),
  KEY `dp_scope_idx` (`sub_institute_id`,`scope_type`,`module_key`,`deleted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- department_process_steps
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

-- department_process_edges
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

-- department_process_versions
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

-- department_process_runs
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
  `scope_type` varchar(20) NOT NULL DEFAULT 'department',
  `module_key` varchar(100) DEFAULT NULL,
  `submodule_key` varchar(150) DEFAULT NULL,
  `subject_label` varchar(191) DEFAULT NULL,
  `syear` varchar(10) DEFAULT NULL,
  `start_key` varchar(100) DEFAULT NULL,
  `legacy_ref` varchar(60) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dpr_legacy_unique` (`sub_institute_id`,`legacy_ref`),
  UNIQUE KEY `dpr_start_key_unique` (`sub_institute_id`,`start_key`),
  KEY `department_process_runs_tenant_dept_status_index` (`sub_institute_id`,`department_id`,`status`),
  KEY `department_process_runs_process_id_index` (`process_id`),
  KEY `department_process_runs_department_id_index` (`department_id`),
  KEY `department_process_runs_sub_institute_id_index` (`sub_institute_id`),
  KEY `dpr_scope_idx` (`sub_institute_id`,`scope_type`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- department_process_run_steps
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
  KEY `department_process_run_steps_assignee_user_id_index` (`assignee_user_id`),
  KEY `dprs_task_idx` (`task_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- department_process_run_events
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

-- department_process_task_drafts
CREATE TABLE `department_process_task_drafts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `process_id` bigint(20) unsigned NOT NULL,
  `department_id` bigint(20) unsigned NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `task_id` bigint(20) unsigned NOT NULL,
  `task_ref` varchar(64) NOT NULL,
  `category` varchar(30) NOT NULL,
  `title` varchar(255) NOT NULL,
  `assignee_id` bigint(20) unsigned DEFAULT NULL,
  `idempotency_key` varchar(100) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dept_process_task_drafts_process_ref_unique` (`process_id`,`task_ref`),
  KEY `department_process_task_drafts_process_id_index` (`process_id`),
  KEY `department_process_task_drafts_department_id_index` (`department_id`),
  KEY `department_process_task_drafts_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- task_links
CREATE TABLE `task_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `task_id` bigint(20) unsigned NOT NULL,
  `source_type` varchar(40) NOT NULL,
  `source_id` bigint(20) unsigned NOT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `source_completed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `task_links_source_unique` (`sub_institute_id`,`source_type`,`source_id`),
  UNIQUE KEY `task_links_task_unique` (`sub_institute_id`,`task_id`),
  KEY `task_links_task_idx` (`task_id`)
) ENGINE=InnoDB AUTO_INCREMENT=34 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- task_management_idempotency_keys
CREATE TABLE `task_management_idempotency_keys` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `idempotency_key` varchar(100) NOT NULL,
  `task_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=296 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB AUTO_INCREMENT=515 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB AUTO_INCREMENT=20633 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB AUTO_INCREMENT=99353 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- academic_year
CREATE TABLE `academic_year` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `syear` varchar(10) DEFAULT NULL,
  `sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(191) DEFAULT NULL,
  `short_name` varchar(191) DEFAULT NULL,
  `sort_order` int(11) DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `post_start_date` date DEFAULT NULL,
  `post_end_date` date DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `academic_year_syear_index` (`syear`),
  KEY `academic_year_sub_institute_id_index` (`sub_institute_id`),
  KEY `academic_year_title_index` (`title`),
  KEY `academic_year_short_name_index` (`short_name`),
  KEY `academic_year_sort_order_index` (`sort_order`),
  KEY `academic_year_start_date_index` (`start_date`),
  KEY `academic_year_end_date_index` (`end_date`),
  KEY `academic_year_post_start_date_index` (`post_start_date`),
  KEY `academic_year_post_end_date_index` (`post_end_date`),
  CONSTRAINT `academic_year_sub_institute_id_foreign` FOREIGN KEY (`sub_institute_id`) REFERENCES `school_setup` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB AUTO_INCREMENT=125 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

