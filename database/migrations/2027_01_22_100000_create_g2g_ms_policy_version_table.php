<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Services > Master Setup: the ONE table every business policy is stored in (docs/platform-services/master-setup/PLAN-APPROVED-2026-12-21.md, Part 4.2).
 *
 * A policy is not edited, it is superseded. Each row is a VERSION of the policy of one AREA (for example `leave.policy`) for one SCOPE (the whole organisation, a department, an
 * employee category, or one employee), valid from `effective_from`. The version in force on date D for a scope is the row with the highest `version_no` whose `effective_from` is on
 * or before D. Ending an exception is a new version with `state = 'inherit'` (no payload): the scope then falls back to the next wider scope. Nothing is updated and nothing is deleted,
 * so a change can never rewrite history, and every decision made later can name the exact version it was made under.
 *
 * Shape decisions, all from docs/agentic-crm/DB-RULES.md:
 *   - `sub_institute_id` BIGINT UNSIGNED NOT NULL and part of the unique index (a read for another organisation finds nothing).
 *   - No foreign keys (loose pointers only), no JSON column (live is MariaDB 10.1.48): the payload is LONGTEXT holding JSON, validated in code against the area's schema.
 *   - DATETIME columns written explicitly, never `TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP` (live has explicit_defaults_for_timestamp = OFF, which adds ON UPDATE to the first one).
 *   - Indexed varchars are short: the unique index is 8 + 64x4 + 16x4 + 64x4 + 4 = 588 bytes, under the 767-byte limit of live's Compact row format with utf8mb4.
 *   - `scope_id` is '' (empty), not NULL, for the organisation scope, so the unique index really is unique.
 *
 * Additive and re-runnable (guarded). A new table: `down()` drops only what `up()` created.
 *
 *   php artisan migrate --path=database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const TABLE = 'g2g_ms_policy_version';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('CREATE TABLE `' . self::TABLE . '` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `area_key` VARCHAR(64) NOT NULL,
                `scope_type` VARCHAR(16) NOT NULL,
                `scope_id` VARCHAR(64) NOT NULL DEFAULT \'\',
                `version_no` INT UNSIGNED NOT NULL,
                `effective_from` DATE NOT NULL,
                `state` VARCHAR(8) NOT NULL DEFAULT \'set\',
                `payload` LONGTEXT NULL,
                `schema_version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                `change_note` VARCHAR(255) NULL,
                `created_by` BIGINT UNSIGNED NULL,
                `created_at` DATETIME NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_ms_policy_version` (`sub_institute_id`, `area_key`, `scope_type`, `scope_id`, `version_no`),
                KEY `ix_ms_policy_lookup` (`sub_institute_id`, `area_key`, `scope_type`, `scope_id`, `effective_from`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            return;
        }

        // sqlite: the PHPUnit database.
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('area_key', 64);
            $table->string('scope_type', 16);
            $table->string('scope_id', 64)->default('');
            $table->unsignedInteger('version_no');
            $table->date('effective_from');
            $table->string('state', 8)->default('set');
            $table->longText('payload')->nullable();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->string('change_note', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->unique(['sub_institute_id', 'area_key', 'scope_type', 'scope_id', 'version_no'], 'uq_ms_policy_version');
            $table->index(['sub_institute_id', 'area_key', 'scope_type', 'scope_id', 'effective_from'], 'ix_ms_policy_lookup');
        });
    }

    public function down(): void
    {
        if ($this->tableExists(self::TABLE)) {
            Schema::drop(self::TABLE);
        }
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite (the PHPUnit database) has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
