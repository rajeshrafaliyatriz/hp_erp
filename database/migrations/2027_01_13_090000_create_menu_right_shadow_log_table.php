<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D1 (14 Dec 2026): THE LOG OF WHAT MENU-RIGHT ENFORCEMENT WOULD HAVE REFUSED.
 *
 *   php artisan migrate --path=database/migrations/2027_01_13_090000_create_menu_right_shadow_log_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_13_090000_create_menu_right_shadow_log_table.php
 *
 * In SHADOW mode (config/menu_rights_enforcement.php) nothing is refused: a write that succeeded although the caller's role does not hold the right on the screen it belongs to is
 * counted here, once per (day, organisation, role, rule, method, route, action, mode), with a hit counter. After the observation period `php artisan rights:shadow-report` says who
 * would have been refused, and only then is a rule switched to enforce. In ENFORCE mode the refusals are counted the same way (mode = 'enforced'), so a wrong refusal is seen at once.
 *
 * One row per fingerprint, so the table stays small: days x roles x routes, not requests. `fingerprint` is the UNIQUE key that makes the count race-safe (two requests at once cannot
 * create two rows). No personal data: the user id is the last person seen on that row, nothing else about them is stored, and no request body or URL parameter is kept (`route` is the
 * route's URI TEMPLATE, e.g. api/x/{id}).
 *
 * Additive and guarded (DB-RULES.md): no foreign keys, no JSON (live is MariaDB 10.1), tenant and role columns BIGINT UNSIGNED, explicit nullable timestamps (live runs with
 * explicit_defaults_for_timestamp OFF, where a NOT NULL timestamp silently gains ON UPDATE CURRENT_TIMESTAMP), every indexed string at most 191 characters (utf8mb4 on a host without
 * large prefixes). Guarded on table existence. down() removes only this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('menu_right_shadow_log')) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(<<<'SQL'
CREATE TABLE `menu_right_shadow_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `fingerprint` CHAR(40) NOT NULL,
  `day` DATE NOT NULL,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `profile_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `rule` VARCHAR(64) NOT NULL,
  `menu_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `method` VARCHAR(8) NOT NULL,
  `route` VARCHAR(191) NOT NULL,
  `action` VARCHAR(16) NOT NULL,
  `mode` VARCHAR(10) NOT NULL,
  `hits` INT UNSIGNED NOT NULL DEFAULT 1,
  `last_status` SMALLINT UNSIGNED NULL DEFAULT NULL,
  `first_seen_at` TIMESTAMP NULL DEFAULT NULL,
  `last_seen_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `menu_right_shadow_log_fingerprint_unique` (`fingerprint`),
  KEY `menu_right_shadow_log_rule_day_idx` (`rule`, `day`),
  KEY `menu_right_shadow_log_tenant_day_idx` (`sub_institute_id`, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

            return;
        }

        Schema::create('menu_right_shadow_log', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 40)->unique('menu_right_shadow_log_fingerprint_unique');
            $table->date('day');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('profile_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('rule', 64);
            $table->unsignedBigInteger('menu_id')->nullable();
            $table->string('method', 8);
            $table->string('route', 191);
            $table->string('action', 16);
            $table->string('mode', 10);
            $table->unsignedInteger('hits')->default(1);
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->index(['rule', 'day'], 'menu_right_shadow_log_rule_day_idx');
            $table->index(['sub_institute_id', 'day'], 'menu_right_shadow_log_tenant_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_right_shadow_log');
    }
};
