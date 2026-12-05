<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The place reference tables (1 Dec 2026; Docs/agentic-crm/briefs/GEO-CONTRACT.md): Region (zone) > State > City as rows with ids, so a lead, a signal or an organisation can POINT at
 * a place instead of holding free text. They are the same public data the application already ships as files under resources/data/locations (Countries States Cities Database,
 * ODbL 1.0) plus the six India zones; `php artisan geo:import` fills them.
 *
 *   geo_zones    6 rows (north, central, east, west, south, north_east)
 *   geo_states   every state / province of the data; zone_id for India (the MHA zonal councils + the North Eastern Council); zone_basis says if the zone is `council` or `assumed`
 *   geo_cities   cities of the countries imported (India first); state_id points at geo_states
 *   geo_aliases  other spellings of a state or city (Orissa > Odisha, Bangalore > Bengaluru)
 *
 * GLOBAL reference data: no tenant column. Our own surrogate ids; a refresh matches on (country_code, code) / (country_code, source_id) and never renumbers, and a row that disappears
 * from the source is retired (retired_at), never deleted, so an id stored on a lead stays valid for good. name_key is GeoKey::of(name), the one matching key.
 *
 * ADDITIVE and idempotent: each table is created only when it is missing. Raw DDL on MySQL / MariaDB with the charset stated (dev's default is latin1), the portable Schema call on sqlite
 * (the PHPUnit database). No foreign key and no JSON column: the live host is MariaDB 10.1.48. Every indexed text column is far inside the 767-byte limit of the Compact row format
 * (name_key VARCHAR(150) utf8mb4 = 600 bytes). down() drops only these four tables.
 *
 *   php artisan migrate --path=database/migrations/2027_01_01_090000_create_geo_reference_tables.php
 */
return new class extends Migration
{
    private const TABLES = ['geo_zones', 'geo_states', 'geo_cities', 'geo_aliases'];

    public function up(): void
    {
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        $tail = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        if (! Schema::hasTable('geo_zones')) {
            if ($mysql) {
                DB::statement('CREATE TABLE `geo_zones` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `code` VARCHAR(20) NOT NULL,
                    `name` VARCHAR(60) NOT NULL,
                    `sort_order` SMALLINT NOT NULL DEFAULT 0,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    `updated_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `geo_zones_code` (`code`)
                ' . $tail);
            } else {
                Schema::create('geo_zones', function (Blueprint $t) {
                    $t->increments('id');
                    $t->string('code', 20)->unique('geo_zones_code');
                    $t->string('name', 60);
                    $t->smallInteger('sort_order')->default(0);
                    $t->timestamps();
                });
            }
        }

        if (! Schema::hasTable('geo_states')) {
            if ($mysql) {
                DB::statement('CREATE TABLE `geo_states` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `country_code` CHAR(2) NOT NULL,
                    `code` VARCHAR(10) NOT NULL,
                    `name` VARCHAR(120) NOT NULL,
                    `kind` VARCHAR(60) NULL DEFAULT NULL,
                    `zone_id` INT UNSIGNED NULL DEFAULT NULL,
                    `zone_basis` VARCHAR(12) NULL DEFAULT NULL,
                    `name_key` VARCHAR(120) NOT NULL,
                    `source_version` VARCHAR(40) NULL DEFAULT NULL,
                    `retired_at` TIMESTAMP NULL DEFAULT NULL,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    `updated_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `geo_states_country_code` (`country_code`, `code`),
                    KEY `geo_states_country_name` (`country_code`, `name_key`),
                    KEY `geo_states_zone` (`zone_id`)
                ' . $tail);
            } else {
                Schema::create('geo_states', function (Blueprint $t) {
                    $t->increments('id');
                    $t->string('country_code', 2);
                    $t->string('code', 10);
                    $t->string('name', 120);
                    $t->string('kind', 60)->nullable();
                    $t->unsignedInteger('zone_id')->nullable();
                    $t->string('zone_basis', 12)->nullable();
                    $t->string('name_key', 120);
                    $t->string('source_version', 40)->nullable();
                    $t->timestamp('retired_at')->nullable();
                    $t->timestamps();
                    $t->unique(['country_code', 'code'], 'geo_states_country_code');
                    $t->index(['country_code', 'name_key'], 'geo_states_country_name');
                    $t->index('zone_id', 'geo_states_zone');
                });
            }
        }

        if (! Schema::hasTable('geo_cities')) {
            if ($mysql) {
                DB::statement('CREATE TABLE `geo_cities` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `state_id` INT UNSIGNED NOT NULL,
                    `country_code` CHAR(2) NOT NULL,
                    `name` VARCHAR(150) NOT NULL,
                    `name_key` VARCHAR(150) NOT NULL,
                    `source_id` INT UNSIGNED NOT NULL,
                    `retired_at` TIMESTAMP NULL DEFAULT NULL,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    `updated_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `geo_cities_country_source` (`country_code`, `source_id`),
                    KEY `geo_cities_state_name` (`state_id`, `name_key`),
                    KEY `geo_cities_country_name` (`country_code`, `name_key`)
                ' . $tail);
            } else {
                Schema::create('geo_cities', function (Blueprint $t) {
                    $t->increments('id');
                    $t->unsignedInteger('state_id');
                    $t->string('country_code', 2);
                    $t->string('name', 150);
                    $t->string('name_key', 150);
                    $t->unsignedInteger('source_id');
                    $t->timestamp('retired_at')->nullable();
                    $t->timestamps();
                    $t->unique(['country_code', 'source_id'], 'geo_cities_country_source');
                    $t->index(['state_id', 'name_key'], 'geo_cities_state_name');
                    $t->index(['country_code', 'name_key'], 'geo_cities_country_name');
                });
            }
        }

        if (! Schema::hasTable('geo_aliases')) {
            if ($mysql) {
                DB::statement('CREATE TABLE `geo_aliases` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `country_code` CHAR(2) NOT NULL,
                    `kind` VARCHAR(8) NOT NULL,
                    `alias_key` VARCHAR(150) NOT NULL,
                    `target_id` INT UNSIGNED NOT NULL,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    `updated_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `geo_aliases_lookup` (`country_code`, `kind`, `alias_key`)
                ' . $tail);
            } else {
                Schema::create('geo_aliases', function (Blueprint $t) {
                    $t->increments('id');
                    $t->string('country_code', 2);
                    $t->string('kind', 8);
                    $t->string('alias_key', 150);
                    $t->unsignedInteger('target_id');
                    $t->timestamps();
                    $t->unique(['country_code', 'kind', 'alias_key'], 'geo_aliases_lookup');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
