-- tblcustom_fields
CREATE TABLE `tblcustom_fields` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `table_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `crud_table` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `table_alias` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tab_sort_order` int(11) DEFAULT NULL,
  `field_name` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `column_header` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `field_label` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` int(11) NOT NULL DEFAULT '1',
  `sort_order` int(11) DEFAULT NULL,
  `field_type` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `field_message` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `file_size_max` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `min_value` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `max_value` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `validation_pattern` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `required` int(11) NOT NULL DEFAULT '0',
  `is_deleted` char(1) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'N',
  `common_to_all` int(11) NOT NULL DEFAULT '0',
  `sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `deleted_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tblcustom_fields_sub_institute_id_index` (`sub_institute_id`),
  KEY `tblcustom_fields_created_by_index` (`created_by`),
  KEY `tblcustom_fields_updated_by_index` (`updated_by`),
  KEY `tblcustom_fields_deleted_by_index` (`deleted_by`),
  CONSTRAINT `tblcustom_fields_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `tblcustom_fields_deleted_by_foreign` FOREIGN KEY (`deleted_by`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `tblcustom_fields_sub_institute_id_foreign` FOREIGN KEY (`sub_institute_id`) REFERENCES `school_setup` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `tblcustom_fields_updated_by_foreign` FOREIGN KEY (`updated_by`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tblfields_data
CREATE TABLE `tblfields_data` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `field_id` bigint(20) unsigned NOT NULL,
  `display_text` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `display_value` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_on` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `tblfields_data_field_id_index` (`field_id`),
  CONSTRAINT `tblfields_data_field_id_foreign` FOREIGN KEY (`field_id`) REFERENCES `tblcustom_fields` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- g2g_custom_field_values
CREATE TABLE `g2g_custom_field_values` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `field_id` bigint(20) unsigned NOT NULL,
  `record_table` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `record_id` bigint(20) unsigned NOT NULL,
  `value` text COLLATE utf8mb4_unicode_ci,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_cfv_record_field_unique` (`record_table`,`record_id`,`field_id`),
  KEY `g2g_cfv_record_idx` (`record_table`,`record_id`),
  KEY `g2g_cfv_tenant_field_idx` (`sub_institute_id`,`field_id`)
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- crm_picklist_values
CREATE TABLE `crm_picklist_values` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `module` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `field_key` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `label` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT '0',
  `color` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT '0',
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `crm_picklist_unique` (`module`,`field_key`,`value`)
) ENGINE=InnoDB AUTO_INCREMENT=230 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- school_setup
CREATE TABLE `school_setup` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `SchoolName` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ShortCode` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ContactPerson` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `Mobile` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `Email` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ReceiptHeader` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ReceiptAddress` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `FeeEmail` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ReceiptContact` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `SortOrder` int(11) DEFAULT '0',
  `Logo` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `client_id` bigint(20) unsigned DEFAULT NULL,
  `is_lms` char(1) COLLATE utf8mb4_unicode_ci DEFAULT 'N',
  `cheque_return_charges` int(11) DEFAULT NULL,
  `syear` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `expire_date` date DEFAULT NULL,
  `outbound_email_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `given_space_mb` int(11) DEFAULT NULL,
  `institute_type` text COLLATE utf8mb4_unicode_ci,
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
) ENGINE=InnoDB AUTO_INCREMENT=28 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- group_admins
CREATE TABLE `group_admins` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `parent_sub_institute_id` bigint(20) unsigned NOT NULL,
  `note` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `granted_by` bigint(20) unsigned DEFAULT NULL,
  `granted_at` timestamp NULL DEFAULT NULL,
  `revoked_by` bigint(20) unsigned DEFAULT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `group_admins_user_parent_unique` (`user_id`,`parent_sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- group_delegates
CREATE TABLE `group_delegates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `home_user_id` bigint(20) unsigned NOT NULL,
  `parent_sub_institute_id` bigint(20) unsigned NOT NULL,
  `child_sub_institute_id` bigint(20) unsigned NOT NULL,
  `delegate_user_id` bigint(20) unsigned NOT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `group_delegates_home_child_unique` (`home_user_id`,`child_sub_institute_id`),
  KEY `group_delegates_delegate_idx` (`delegate_user_id`),
  KEY `group_delegates_parent_child_idx` (`parent_sub_institute_id`,`child_sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- platform_owners
CREATE TABLE `platform_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `note` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `granted_by` bigint(20) unsigned DEFAULT NULL,
  `granted_at` timestamp NULL DEFAULT NULL,
  `revoked_by` bigint(20) unsigned DEFAULT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `platform_owners_user_id_unique` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

