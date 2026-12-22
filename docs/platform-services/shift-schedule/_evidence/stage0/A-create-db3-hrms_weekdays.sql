-- host: db3, table: hrms_weekdays, captured 2026-12-22 (read-only SHOW CREATE TABLE) [verified]
CREATE TABLE `hrms_weekdays` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `day` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `day_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sub_institute_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `deleted_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `hrms_weekdays_created_by_index` (`created_by`),
  KEY `hrms_weekdays_updated_by_index` (`updated_by`),
  KEY `hrms_weekdays_deleted_by_index` (`deleted_by`),
  KEY `hrms_weekdays_sub_institute_id` (`sub_institute_id`),
  CONSTRAINT `hrms_weekdays_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `hrms_weekdays_deleted_by_foreign` FOREIGN KEY (`deleted_by`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `hrms_weekdays_sub_institute_id` FOREIGN KEY (`sub_institute_id`) REFERENCES `school_setup` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION,
  CONSTRAINT `hrms_weekdays_updated_by_foreign` FOREIGN KEY (`updated_by`) REFERENCES `tbluser` (`id`) ON DELETE NO ACTION ON UPDATE NO ACTION
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
