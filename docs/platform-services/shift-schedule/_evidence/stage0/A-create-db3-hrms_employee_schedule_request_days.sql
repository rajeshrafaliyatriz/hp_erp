-- host: db3, table: hrms_employee_schedule_request_days, captured 2026-12-22 (read-only SHOW CREATE TABLE) [verified]
CREATE TABLE `hrms_employee_schedule_request_days` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` bigint(20) unsigned NOT NULL,
  `weekday` varchar(9) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_working` tinyint(1) NOT NULL DEFAULT '1',
  `in_time` time DEFAULT NULL,
  `out_time` time DEFAULT NULL,
  `current_is_working` tinyint(4) DEFAULT NULL,
  `current_in_time` time DEFAULT NULL,
  `current_out_time` time DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hesrd_request_weekday_uniq` (`request_id`,`weekday`),
  KEY `hesrd_request_idx` (`request_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
