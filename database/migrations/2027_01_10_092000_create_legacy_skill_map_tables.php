<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (L1 THE LEGACY SKILL MIGRATION, step M1, 7 Dec 2026; Track L1-A). NOT in database/migrations yet: the lead moves it there and runs it on dev first. DB3 / live only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_092000_create_legacy_skill_map_tables.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_092000_create_legacy_skill_map_tables.php     (after the owner's go)
 *
 * TWO NEW, EMPTY TABLES; NOTHING IS ALTERED AND NOTHING IS COPIED HERE (the copying is the artisan commands `legacy-skills:*`, a dry run by default).
 *
 *   legacy_skill_map        "old id -> new id", one row per (organisation, entity, legacy table, legacy id). The ONE place that records where an old row went, why it was held back, and where it came
 *                           from (O*NET / SSG / ESCO letter and code, the catalogue row). `sub_institute_id` is the organisation of the NEW row; 0 = the shared platform catalogue (it has no organisation).
 *                           `run_id` is on every row, so a run can be taken back exactly (delete by run_id) and nothing legacy is ever touched.
 *   role_skill_reference    the old role-skill requirement (`s_user_skill_jobrole`, 87,804 rows) as a NON-ENFORCING reference: which skill a role was once said to need, at which level 1-5. The engine does NOT
 *                           read it (it reads `jobrole_competency_map`); HR promotes a row to a real requirement per role later (track L1-B). `competency_id` is set only then. `run_id` is the run that created it.
 *
 * WHY NEW COLUMNS ARE NOT ADDED TO `competency`, `competency_kasba_item` OR `s_users_skills` (audit part 3): hot tables, shared by the running application and by the FO3 / FO5 forms; live is MariaDB 10.1; and the
 * provenance is read through the map ("Source: O*NET 2.A.1.b"). Rules (docs/agentic-crm/DB-RULES.md): additive; tenant column BIGINT UNSIGNED NOT NULL and the first column of every unique key; no foreign
 * keys (loose pointers, like every table of this module); no JSON; utf8mb4_unicode_ci stated (the tables joined to these two are all utf8mb4_unicode_ci: SHOW CREATE TABLE checked on dev and live, 7 Dec); nullable
 * timestamps only (live runs explicit_defaults_for_timestamp OFF); guarded through information_schema (live is MariaDB 10.1, where Schema::hasTable() throws) and repeatable.
 *
 * KEY WIDTHS (utf8mb4 = 4 bytes a character): uq_lsm_legacy = 8 + 24*4 + 48*4 + 8 = 304 bytes; ix_lsm_code = 8 + 4 + 64*4 = 268 bytes; uq_rsr = 24 bytes. All under the 767-byte per-column and the 3,072-byte key limits of
 * MariaDB 10.1 InnoDB.
 *
 * UNDO: down() drops only these two tables, and only while they are EMPTY (a table holding rows is the record of a migration: it is never dropped by a rollback; the owner decides).
 */
return new class extends Migration
{
    private const MAP = 'legacy_skill_map';

    private const REFERENCE = 'role_skill_reference';

    public function up(): void
    {
        $this->createMap();
        $this->createReference();
    }

    public function down(): void
    {
        foreach ([self::REFERENCE, self::MAP] as $table) {
            if ($this->tableExists($table) && DB::table($table)->count() === 0) {
                Schema::dropIfExists($table);
            }
        }
    }

    private function createMap(): void
    {
        if ($this->tableExists(self::MAP)) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement(
                'CREATE TABLE `legacy_skill_map` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `entity` VARCHAR(24) NOT NULL,
                    `legacy_table` VARCHAR(48) NOT NULL,
                    `legacy_id` BIGINT UNSIGNED NOT NULL,
                    `new_table` VARCHAR(48) NULL,
                    `new_id` BIGINT UNSIGNED NULL,
                    `skip_reason` VARCHAR(40) NULL,
                    `source_framework` CHAR(1) NULL,
                    `source_code` VARCHAR(64) NULL,
                    `source_sector` VARCHAR(191) NULL,
                    `source_version` VARCHAR(24) NULL,
                    `catalogue_id` BIGINT UNSIGNED NULL,
                    `legacy_level` VARCHAR(20) NULL,
                    `run_id` VARCHAR(32) NOT NULL,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    `updated_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_lsm_legacy` (`sub_institute_id`, `entity`, `legacy_table`, `legacy_id`),
                    KEY `ix_lsm_new` (`new_table`, `new_id`),
                    KEY `ix_lsm_code` (`sub_institute_id`, `source_framework`, `source_code`),
                    KEY `ix_lsm_run` (`run_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        // sqlite (the PHPUnit database): the same columns through the portable builder, so the tests build the very tables this file builds.
        Schema::create(self::MAP, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('entity', 24);
            $table->string('legacy_table', 48);
            $table->unsignedBigInteger('legacy_id');
            $table->string('new_table', 48)->nullable();
            $table->unsignedBigInteger('new_id')->nullable();
            $table->string('skip_reason', 40)->nullable();
            $table->string('source_framework', 1)->nullable();
            $table->string('source_code', 64)->nullable();
            $table->string('source_sector', 191)->nullable();
            $table->string('source_version', 24)->nullable();
            $table->unsignedBigInteger('catalogue_id')->nullable();
            $table->string('legacy_level', 20)->nullable();
            $table->string('run_id', 32);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['sub_institute_id', 'entity', 'legacy_table', 'legacy_id'], 'uq_lsm_legacy');
            $table->index(['new_table', 'new_id'], 'ix_lsm_new');
            $table->index(['sub_institute_id', 'source_framework', 'source_code'], 'ix_lsm_code');
            $table->index('run_id', 'ix_lsm_run');
        });
    }

    private function createReference(): void
    {
        if ($this->tableExists(self::REFERENCE)) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement(
                'CREATE TABLE `role_skill_reference` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `jobrole_id` BIGINT UNSIGNED NOT NULL,
                    `skill_item_id` BIGINT UNSIGNED NOT NULL,
                    `required_level` TINYINT UNSIGNED NOT NULL,
                    `competency_id` BIGINT UNSIGNED NULL,
                    `source_framework` CHAR(1) NULL,
                    `source_code` VARCHAR(64) NULL,
                    `legacy_row_id` BIGINT UNSIGNED NULL,
                    `run_id` VARCHAR(32) NULL,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    `updated_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_rsr` (`sub_institute_id`, `jobrole_id`, `skill_item_id`),
                    KEY `ix_rsr_item` (`sub_institute_id`, `skill_item_id`),
                    KEY `ix_rsr_comp` (`competency_id`),
                    KEY `ix_rsr_run` (`run_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create(self::REFERENCE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('jobrole_id');
            $table->unsignedBigInteger('skill_item_id');
            $table->unsignedTinyInteger('required_level');
            $table->unsignedBigInteger('competency_id')->nullable();
            $table->string('source_framework', 1)->nullable();
            $table->string('source_code', 64)->nullable();
            $table->unsignedBigInteger('legacy_row_id')->nullable();
            $table->string('run_id', 32)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['sub_institute_id', 'jobrole_id', 'skill_item_id'], 'uq_rsr');
            $table->index(['sub_institute_id', 'skill_item_id'], 'ix_rsr_item');
            $table->index('competency_id', 'ix_rsr_comp');
            $table->index('run_id', 'ix_rsr_run');
        });
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(string $table): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasTable($table);
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        ));
    }
};
