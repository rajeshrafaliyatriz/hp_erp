<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE SUPPORT PROJECTS SUB-MODULE IS REMOVED (owner decision, 22 Dec 2026: "remove it from backend, frontend and database"): this file takes out the database objects that the three
 * migrations of 2027_01_20_09xxxx added for it. It is the one place where the additive-only default of DB-RULES is overridden on purpose, and only for these objects.
 *
 *   task_management_projects.project_kind        VARCHAR(20) NOT NULL DEFAULT 'STANDARD'   and its key tm_projects_tenant_kind_idx (sub_institute_id, project_kind)
 *   task_management_projects.parent_project_id   BIGINT UNSIGNED NULL                      and its key tm_projects_parent_idx (parent_project_id)
 *   task_management_project_tickets              the loose links between a project and a ticket
 *   tblmenumaster_g2g  the row whose access_link is /module/crm/support/projects, and the rows of tblgroupwise_rights_g2g that hang on it
 *
 * NO OTHER TABLE IS TOUCHED, and no row of task_management_projects is changed: every project keeps all its other columns and rows. What is lost is only what the dropped objects held (on live:
 * project 14's "Part of" link and its ticket link; the lead saves them first, in `_evidence/live-support-rows-before-20261222.json`, and takes a before-image of the menu rows).
 *
 * The menu row is matched by its access_link, never by its id (the ids differ between hosts), and only when no other menu row has it as parent. `php artisan support-projects:retire-menu`
 * does the same for the menu row, with a before-image; a host where it already ran finds nothing here to do.
 *
 * Guarded and repeatable (DB-RULES 7): each key, each column, the table and the menu row are checked on their own, so a second run changes nothing and a host that has only some of them loses
 * only those. Raw ALTER for mysql / mariadb (ONE statement, so the table is rebuilt once), Blueprint for sqlite (the PHPUnit database). Existence is asked with the literal
 * `SHOW COLUMNS ... LIKE` and `SHOW INDEX ... WHERE Key_name =` forms (the names are constants of this file, nothing is bound: MariaDB 10.1 refuses a bound SHOW ... LIKE), never through
 * ColumnExists::has(). No JSON column, nothing MariaDB 10.1.48 cannot run.
 *
 * `down()` puts the two columns, their two keys and the (empty) ticket table back exactly as the earlier migrations made them. It does NOT put the menu row back (use the before-image of
 * `support-projects:retire-menu --restore=<file>`), and it cannot bring the rows that were in the dropped columns and table back.
 *
 * RUN ON ONE HOST AT A TIME, one file, after the code that no longer reads the columns is live (the lead's order; live after a zz_probe_ rehearsal):
 *   php artisan migrate --path=database/migrations/2027_01_24_090000_drop_support_projects_objects.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_24_090000_drop_support_projects_objects.php
 */
return new class extends Migration
{
    private const TABLE = 'task_management_projects';

    private const TICKETS_TABLE = 'task_management_project_tickets';

    private const KIND_KEY = 'tm_projects_tenant_kind_idx';

    private const PARENT_KEY = 'tm_projects_parent_idx';

    private const MENU_LINK = '/module/crm/support/projects';

    public function up(): void
    {
        $this->dropProjectColumns();
        $this->dropTicketLinks();
        $this->removeMenuRow();
    }

    public function down(): void
    {
        $this->restoreProjectColumns();
        $this->restoreTicketLinks();
        // The menu row is not put back here: its before-image (support-projects:retire-menu --restore) is the way back for it.
    }

    // ── the two columns and their keys ───────────────────────────────────────────────────────────────────────────────────────────────────

    private function dropProjectColumns(): void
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

    private function restoreProjectColumns(): void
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

    // ── the ticket links ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function dropTicketLinks(): void
    {
        if (Schema::hasTable(self::TICKETS_TABLE)) {
            Schema::drop(self::TICKETS_TABLE);
        }
    }

    /** The table exactly as 2027_01_20_090100 made it (empty: its rows are not recoverable). */
    private function restoreTicketLinks(): void
    {
        if (Schema::hasTable(self::TICKETS_TABLE)) {
            return;
        }

        if ($this->isMysqlFamily()) {
            DB::statement(<<<'SQL'
CREATE TABLE `task_management_project_tickets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `ticket_id` BIGINT UNSIGNED NOT NULL,
  `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tm_project_ticket_unique` (`sub_institute_id`, `ticket_id`),
  KEY `tm_project_ticket_project_idx` (`sub_institute_id`, `project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

            return;
        }

        Schema::create(self::TICKETS_TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['sub_institute_id', 'ticket_id'], 'tm_project_ticket_unique');
            $table->index(['sub_institute_id', 'project_id'], 'tm_project_ticket_project_idx');
        });
    }

    // ── the menu row ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Only the rows whose access_link is exactly the Support Projects address, only when no other menu row hangs under one of them, and the delete statement repeats the address.
     * Their rights go first, in the same transaction.
     */
    private function removeMenuRow(): void
    {
        if (! Schema::hasTable('tblmenumaster_g2g')) {
            return;
        }

        $ids = DB::table('tblmenumaster_g2g')->where('access_link', self::MENU_LINK)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return;
        }
        if (DB::table('tblmenumaster_g2g')->whereIn('parent_id', $ids)->exists()) {
            return;   // a row that still has children is left alone: deleting it would orphan them
        }

        DB::transaction(function () use ($ids): void {
            if (Schema::hasTable('tblgroupwise_rights_g2g')) {
                DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->delete();
            }
            DB::table('tblmenumaster_g2g')->whereIn('id', $ids)->where('access_link', self::MENU_LINK)->delete();
        });

        // MenuRight::idForAccessLink() remembers a menu id for five minutes: forget it so the deleted row is not looked for.
        try {
            Cache::forget('menu_id_for_link:' . self::MENU_LINK);
        } catch (\Throwable) {
            // a cache that cannot be reached only means the old id is remembered until it expires
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function isMysqlFamily(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function hasColumn(string $column): bool
    {
        if (! $this->isMysqlFamily()) {
            return Schema::hasColumn(self::TABLE, $column);
        }

        // Literal, nothing bound (the column names are constants of this file).
        return DB::select('SHOW COLUMNS FROM `' . self::TABLE . "` LIKE '" . $column . "'") !== [];
    }

    private function hasKey(string $key): bool
    {
        if (! $this->isMysqlFamily()) {
            return Schema::hasIndex(self::TABLE, $key);
        }

        return DB::select('SHOW INDEX FROM `' . self::TABLE . "` WHERE Key_name = '" . $key . "'") !== [];
    }
};
