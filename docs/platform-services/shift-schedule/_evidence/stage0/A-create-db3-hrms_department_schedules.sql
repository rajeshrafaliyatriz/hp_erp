-- host: db3, table: hrms_department_schedules, captured 2026-12-22 (read-only SHOW CREATE TABLE) [verified]
CREATE TABLE `hrms_department_schedules` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `department_id` bigint(20) unsigned NOT NULL,
  `weekday` varchar(9) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_working` tinyint(1) NOT NULL DEFAULT '1',
  `in_time` time DEFAULT NULL,
  `out_time` time DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hds_tenant_dept_weekday_uniq` (`sub_institute_id`,`department_id`,`weekday`),
  KEY `hds_tenant_dept_idx` (`sub_institute_id`,`department_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
