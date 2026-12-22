-- host: db3, table: hrms_employee_roster_provenance, captured 2026-12-22 (read-only SHOW CREATE TABLE) [verified]
CREATE TABLE `hrms_employee_roster_provenance` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `weekday` varchar(9) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_ref_id` bigint(20) unsigned DEFAULT NULL,
  `set_by` bigint(20) unsigned DEFAULT NULL,
  `set_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `herp_tenant_user_weekday_uniq` (`sub_institute_id`,`user_id`,`weekday`),
  KEY `herp_tenant_user_idx` (`sub_institute_id`,`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=99 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
