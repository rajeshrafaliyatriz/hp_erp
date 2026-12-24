-- host: db3, table: tenant_setting, captured 2026-12-22 (read-only SHOW CREATE TABLE) [verified]
CREATE TABLE `tenant_setting` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `setting_key` varchar(96) COLLATE utf8mb4_unicode_ci NOT NULL,
  `setting_value` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tenant_setting` (`sub_institute_id`,`setting_key`),
  KEY `tenant_setting_sub_institute_id_index` (`sub_institute_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
