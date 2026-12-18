<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SUPPORT PROJECTS, migration 1 of 3 (Docs/support-projects/CONTRACT.md D1 and section 3): a Support Project is a row of `task_management_projects`, not a new system.
 *
 *   project_kind       VARCHAR(20) NOT NULL DEFAULT 'STANDARD'   STANDARD | SUPPORT. Every existing row is STANDARD without being touched, so no screen changes.
 *   parent_project_id  BIGINT UNSIGNED NULL                      a loose pointer to the main project (no foreign key: DB-RULES 5); the code keeps it honest and
 *                                                                `php artisan support-projects:integrity` lists the orphans.
 *   KEY (sub_institute_id, project_kind)   and   KEY (parent_project_id)
 *
 * The customer is the existing `crm_organization_id`; departments, manager, sponsor, members, workstreams, milestones and dependencies are the existing ones. NO DATA IS UPDATED here.
 *
 * Guarded and repeatable (DB-RULES 7): each column and each key is checked on its own, so a run on a host that has some of them adds only what is missing, and a second run changes
 * nothing. Raw ALTER for mysql / mariadb (ONE statement, so the table is rebuilt once), Blueprint for sqlite (the PHPUnit database). Existence is asked through information_schema with
 * bound values, which DB-RULES verified on BOTH hosts; never through ColumnExists::has(), whose bound SHOW ... LIKE throws on MariaDB 10.1.
 *
 * `down()` removes only the two keys and the two columns this file adds.
 *
 * RUN ON ONE HOST AT A TIME, one file (the owner's "go" for live, after the zz_probe_ rehearsal of DB-RULES):
 *   php artisan migrate --path=database/migrations/2027_01_20_090000_add_support_project_columns_to_task_management_projects.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_20_090000_add_support_project_columns_to_task_management_projects.php
 */
return new class extends Migration
{
    private const TABLE = 'task_management_projects';

    private const KIND_KEY = 'tm_projects_tenant_kind_idx';

    private const PARENT_KEY = 'tm_projects_parent_idx';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if ($this->isMysqlFamily()) {
            $clauses = [];
            if (! $this->hasColumn('project_kind')) {
                $clauses[] = "ADD COLUMN `project_kind` VARCHAR(20) NOT NULL DEFAULT 'STANDARD'";
            }
            if (! $this->hasColumn('parent_project_id')) {
                $clauses[] = 'ADD COLUMN `parent_project_id` BIGINT UNSIGNED NULL DEFAULT NULL';
            }
            // A key may be added in the same statement as the column it covers.
            if (! $this->hasKey(self::KIND_KEY)) {
                $clauses[] = 'ADD KEY `' . self::KIND_KEY . '` (`sub_institute_id`, `project_kind`)';
            }
            if (! $this->hasKey(self::PARENT_KEY)) {
                $clauses[] = 'ADD KEY `' . self::PARENT_KEY . '` (`parent_project_id`)';
            }
            if ($clauses !== []) {
                DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $clauses));
            }

            return;
        }

        if (! $this->hasColumn('project_kind')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('project_kind', 20)->default('STANDARD');
            });
        }
        if (! $this->hasColumn('parent_project_id')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('parent_project_id')->nullable();
            });
        }
        if (! $this->hasKey(self::KIND_KEY)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(['sub_institute_id', 'project_kind'], self::KIND_KEY);
            });
        }
        if (! $this->hasKey(self::PARENT_KEY)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index('parent_project_id', self::PARENT_KEY);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if ($this->isMysqlFamily()) {
            $clauses = [];
            foreach ([self::KIND_KEY, self::PARENT_KEY] as $key) {
                if ($this->hasKey($key)) {
                    $clauses[] = 'DROP KEY `' . $key . '`';
                }
            }
            foreach (['project_kind', 'parent_project_id'] as $column) {
                if ($this->hasColumn($column)) {
                    $clauses[] = 'DROP COLUMN `' . $column . '`';
                }
            }
            if ($clauses !== []) {
                DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $clauses));
            }

            return;
        }

        // The keys first: a column that a key covers cannot be dropped from sqlite.
        foreach ([self::KIND_KEY, self::PARENT_KEY] as $key) {
            if ($this->hasKey($key)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($key) {
                    $table->dropIndex($key);
                });
            }
        }
        foreach (['project_kind', 'parent_project_id'] as $column) {
            if ($this->hasColumn($column)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    private function isMysqlFamily(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function hasColumn(string $column): bool
    {
        if (! $this->isMysqlFamily()) {
            return Schema::hasColumn(self::TABLE, $column);
        }

        return DB::select(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [self::TABLE, $column]
        ) !== [];
    }

    private function hasKey(string $key): bool
    {
        if (! $this->isMysqlFamily()) {
            return Schema::hasIndex(self::TABLE, $key);
        }

        return DB::select(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [self::TABLE, $key]
        ) !== [];
    }
};
