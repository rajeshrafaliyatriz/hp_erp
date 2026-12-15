# menu_right_shadow_log on db3 / live (128.199.17.97, MariaDB 10.1.48), 14 Dec 2026

Run alone: php artisan migrate --database=live --path=database/migrations/2027_01_13_090000_create_menu_right_shadow_log_table.php, after the rehearsal on a scratch table (shadow-log-rehearsal-db3-20261214.txt). Recorded in `migrations`: {"id":718,"migration":"2027_01_13_090000_create_menu_right_shadow_log_table","batch":527}

```sql
CREATE TABLE `menu_right_shadow_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fingerprint` char(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `day` date NOT NULL,
  `sub_institute_id` bigint(20) unsigned NOT NULL,
  `profile_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `rule` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `menu_id` bigint(20) unsigned DEFAULT NULL,
  `method` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL,
  `route` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `action` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mode` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `hits` int(10) unsigned NOT NULL DEFAULT '1',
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
Scratch table left behind: false
