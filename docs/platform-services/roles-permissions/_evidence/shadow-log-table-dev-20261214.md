# menu_right_shadow_log on dev (202.47.117.220), 14 Dec 2026

Migration: database/migrations/2027_01_13_090000_create_menu_right_shadow_log_table.php, run alone with --path (DB-RULES.md). Recorded in `migrations`: {"id":746,"migration":"2027_01_13_090000_create_menu_right_shadow_log_table","batch":529}

```sql
CREATE TABLE `menu_right_shadow_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fingerprint` char(40) NOT NULL,
  `day` date NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `profile_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `rule` varchar(64) NOT NULL,
  `menu_id` bigint(20) unsigned DEFAULT NULL,
  `method` varchar(8) NOT NULL,
  `route` varchar(191) NOT NULL,
  `action` varchar(16) NOT NULL,
  `mode` varchar(10) NOT NULL,
  `hits` int(10) unsigned NOT NULL DEFAULT 1,
  `last_status` smallint(5) unsigned DEFAULT NULL,
  `first_seen_at` timestamp NULL DEFAULT NULL,
  `last_seen_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `menu_right_shadow_log_fingerprint_unique` (`fingerprint`),
  KEY `menu_right_shadow_log_rule_day_idx` (`rule`,`day`),
  KEY `menu_right_shadow_log_tenant_day_idx` (`sub_institute_id`,`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

Rows at creation: 0
