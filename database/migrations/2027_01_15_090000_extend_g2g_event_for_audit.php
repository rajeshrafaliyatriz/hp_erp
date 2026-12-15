<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AUDIT LOG, STEP 1 - the event store learns to be READ by people.
 *
 * `g2g_event` stays THE append-only record (`docs/phase3/05-data-flow-contracts.md` section 1).
 * Today a row says "type=leave.decided, entity 77, actor 145, payload {...}": true, and unreadable.
 * This migration adds the facts a person needs, written AT THE MOMENT the event happens so that a
 * rename or a delete of the record later cannot change what history says:
 *
 *   module, sub_module   where it happened, in the words of the menu
 *   tier                 security | business | activity (a formal audit fact or ordinary activity)
 *   outcome              success | failure | denied
 *   actor_kind           user | delegate | system | workflow | schedule | import | api
 *   actor_label          the actor's name AS IT WAS then (acting_for_label: the real person behind a delegate)
 *   subject_label        the record's name AS IT WAS then
 *   subject_user_id      the person the record is about (the "my activity" and the people-scope filter)
 *   subject_department_id the department of that person at the time (the department-scope filter)
 *   summary              one plain sentence ("Milan Baldaniya changed the role of Asha Patel from Employee to Department Administrator")
 *   data_quality         full | partial | legacy ("before-values not recorded": never invented)
 *
 * and a child table, `g2g_audit_change`, one row per changed field with the label and the display
 * value stored beside the raw one.
 *
 * STRICTLY ADDITIVE (docs/agentic-crm/DB-RULES.md): every column is NULLable with a NULL default, so
 * the 115 existing writers keep working unchanged and an old row simply has NULLs. Nothing is
 * dropped, renamed or retyped. No JSON column, no generated column, no foreign key (live is MariaDB
 * 10.1.48). Every statement is guarded by information_schema, because Schema::hasTable() and
 * Schema::hasColumn() throw on the 10.1 connection. Raw DDL for MariaDB/MySQL, Blueprint for the
 * sqlite database the PHPUnit suite runs on. Safe to run twice.
 *
 * RUN ONE FILE AT A TIME:
 *   php artisan migrate --path=database/migrations/2027_01_15_090000_extend_g2g_event_for_audit.php
 *   (db3/live only with the owner's word: --database=live --path=...)
 */
return new class extends Migration
{
    /** column => MariaDB definition (all NULL DEFAULT NULL) */
    private const COLUMNS = [
        'module'                => 'VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'sub_module'            => 'VARCHAR(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'tier'                  => 'VARCHAR(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'outcome'               => 'VARCHAR(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'actor_kind'            => 'VARCHAR(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'actor_label'           => 'VARCHAR(160) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'acting_for_label'      => 'VARCHAR(160) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'subject_label'         => 'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'subject_user_id'       => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'subject_department_id' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'summary'               => 'VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'data_quality'          => 'VARCHAR(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
    ];

    /** index name => column list. Every one leads with the tenant, so a tenant never scans another's rows. */
    private const INDEXES = [
        'idx_event_t_module_time'  => ['sub_institute_id', 'module', 'occurred_at'],
        'idx_event_t_actor_time'   => ['sub_institute_id', 'actor_id', 'occurred_at'],
        'idx_event_t_subuser_time' => ['sub_institute_id', 'subject_user_id', 'occurred_at'],
        'idx_event_t_entity_time'  => ['sub_institute_id', 'entity_type', 'entity_id', 'occurred_at'],
    ];

    public function up(): void
    {
        if (! $this->tableExists('g2g_event')) {
            return;
        }

        $sqlite = DB::getDriverName() === 'sqlite';

        $missing = array_filter(
            array_keys(self::COLUMNS),
            fn (string $column) => ! $this->columnExists('g2g_event', $column)
        );

        if ($missing !== []) {
            if ($sqlite) {
                Schema::table('g2g_event', function (Blueprint $table) use ($missing) {
                    foreach ($missing as $column) {
                        if (in_array($column, ['subject_user_id', 'subject_department_id'], true)) {
                            $table->unsignedBigInteger($column)->nullable();
                        } else {
                            $table->string($column, (int) $this->lengthOf($column))->nullable();
                        }
                    }
                });
            } else {
                $parts = array_map(fn (string $column) => 'ADD COLUMN `' . $column . '` ' . self::COLUMNS[$column], $missing);
                DB::statement('ALTER TABLE `g2g_event` ' . implode(', ', $parts));
            }
        }

        foreach (self::INDEXES as $name => $columns) {
            if ($this->indexExists('g2g_event', $name)) {
                continue;
            }

            if ($sqlite) {
                DB::statement('CREATE INDEX "' . $name . '" ON "g2g_event" ("' . implode('", "', $columns) . '")');
            } else {
                DB::statement('ALTER TABLE `g2g_event` ADD INDEX `' . $name . '` (`' . implode('`, `', $columns) . '`)');
            }
        }

        // A search by a person's or a record's name. MariaDB only (the sqlite test database searches with LIKE). If this one statement is
        // refused on some host the screen falls back to LIKE: it is an optimisation, never a requirement.
        if (! $sqlite && ! $this->indexExists('g2g_event', 'ft_event_audit_text')) {
            try {
                DB::statement('ALTER TABLE `g2g_event` ADD FULLTEXT INDEX `ft_event_audit_text` (`actor_label`, `subject_label`, `summary`)');
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if (! $this->tableExists('g2g_audit_change')) {
            if ($sqlite) {
                Schema::create('g2g_audit_change', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('sub_institute_id');
                    $table->unsignedBigInteger('event_id');
                    $table->unsignedSmallInteger('position')->default(0);
                    $table->string('field_key', 64);
                    $table->string('field_label', 120);
                    $table->string('value_type', 12)->default('text');
                    $table->string('change_kind', 12)->default('changed');
                    $table->string('classification', 12)->default('full');
                    $table->string('old_raw', 1000)->nullable();
                    $table->string('new_raw', 1000)->nullable();
                    $table->string('old_display', 500)->nullable();
                    $table->string('new_display', 500)->nullable();
                    $table->dateTime('created_at', 3)->nullable();
                    $table->unique(['sub_institute_id', 'event_id', 'field_key'], 'uq_audit_change');
                    $table->index(['event_id', 'position'], 'idx_audit_change_event');
                    $table->index(['sub_institute_id', 'field_key', 'event_id'], 'idx_audit_change_field');
                });
            } else {
                DB::statement(<<<'SQL'
CREATE TABLE `g2g_audit_change` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `event_id` BIGINT UNSIGNED NOT NULL,
  `position` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `field_key` VARCHAR(64) NOT NULL,
  `field_label` VARCHAR(120) NOT NULL,
  `value_type` VARCHAR(12) NOT NULL DEFAULT 'text',
  `change_kind` VARCHAR(12) NOT NULL DEFAULT 'changed',
  `classification` VARCHAR(12) NOT NULL DEFAULT 'full',
  `old_raw` VARCHAR(1000) NULL DEFAULT NULL,
  `new_raw` VARCHAR(1000) NULL DEFAULT NULL,
  `old_display` VARCHAR(500) NULL DEFAULT NULL,
  `new_display` VARCHAR(500) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_audit_change` (`sub_institute_id`, `event_id`, `field_key`),
  KEY `idx_audit_change_event` (`event_id`, `position`),
  KEY `idx_audit_change_field` (`sub_institute_id`, `field_key`, `event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            }
        }
    }

    /** Reverses ONLY what this file created. The columns and indexes are dropped last, the child table first. */
    public function down(): void
    {
        Schema::dropIfExists('g2g_audit_change');

        if (! $this->tableExists('g2g_event')) {
            return;
        }

        $sqlite = DB::getDriverName() === 'sqlite';

        foreach (array_merge(array_keys(self::INDEXES), ['ft_event_audit_text']) as $name) {
            if ($this->indexExists('g2g_event', $name)) {
                $sqlite
                    ? DB::statement('DROP INDEX "' . $name . '"')
                    : DB::statement('ALTER TABLE `g2g_event` DROP INDEX `' . $name . '`');
            }
        }

        foreach (array_keys(self::COLUMNS) as $column) {
            if ($this->columnExists('g2g_event', $column)) {
                $sqlite
                    ? DB::statement('ALTER TABLE "g2g_event" DROP COLUMN "' . $column . '"')
                    : DB::statement('ALTER TABLE `g2g_event` DROP COLUMN `' . $column . '`');
            }
        }
    }

    private function lengthOf(string $column): int
    {
        return (int) (preg_match('/VARCHAR\((\d+)\)/', self::COLUMNS[$column], $m) ? $m[1] : 255);
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }

    private function columnExists(string $table, string $column): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasColumn($table, $column);
        }

        return DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]) !== [];
    }

    private function indexExists(string $table, string $index): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return DB::select("SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ? LIMIT 1", [$table, $index]) !== [];
        }

        return DB::select('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1', [$table, $index]) !== [];
    }
};
