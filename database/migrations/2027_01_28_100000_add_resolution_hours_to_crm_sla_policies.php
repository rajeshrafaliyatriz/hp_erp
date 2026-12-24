<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Master Setup B9, "finish time per priority" (the owner's answer of 24 Dec 2026): besides the time to give a first reply, a support ticket gets a time to be FINISHED, different for each priority.
 *
 *   crm_sla_policies.resolution_hours   DECIMAL(8,2) NULL, placed right after `response_hours` (same size, same meaning of "hours": working hours when the organisation counts them, otherwise round the clock).
 *                                       NULL means that priority has no finish time. Every row that exists today keeps NULL, so nothing changes for an organisation that saves no finish hours.
 *
 * Nothing else changes: no column on `crm_tickets` (the moment a ticket was finished is read from `crm_ticket_status_history`, which every status change already writes), no index, no foreign key, no
 * data. The back end reads the column only when it is there: a host this file has not reached answers every ticket "no finish time", as before.
 *
 * ADDITIVE and idempotent: the column is added only when it is not there already, and nothing happens when the table is missing. On MySQL / MariaDB the checks are LITERAL `SHOW TABLES LIKE` and
 * `SHOW COLUMNS ... LIKE` statements, never a bound `?` (the live host is MariaDB 10.1.48, which refuses `SHOW ... LIKE ?`) and never `Schema::hasColumn()` (it selects `generation_expression`,
 * a column only MariaDB 10.2 has); then ONE raw `ALTER TABLE`. The portable Schema calls are used only in the sqlite branch (the in-memory database of PHPUnit; sqlite ignores `->after()`, so only the
 * MariaDB statement places the column). `AFTER response_hours` is added only when that column exists. down() drops only this column (the finish hours people saved are lost with it).
 *
 * PREPARED, NOT RUN on any host. It is run on one host at a time, one file, only on the owner's word (dev first, then the scratch-table rehearsal of docs/agentic-crm/DB-RULES.md, then live):
 *   php artisan migrate --path=database/migrations/2027_01_28_100000_add_resolution_hours_to_crm_sla_policies.php
 */
return new class extends Migration
{
    private const TABLE = 'crm_sla_policies';

    private const COLUMN = 'resolution_hours';

    public function up(): void
    {
        if ($this->isMysqlFamily()) {
            if (empty(DB::select("SHOW TABLES LIKE 'crm_sla_policies'"))) {
                return;   // the table's own migration has not run
            }
            if (empty(DB::select("SHOW COLUMNS FROM `crm_sla_policies` LIKE 'resolution_hours'"))) {
                $after = empty(DB::select("SHOW COLUMNS FROM `crm_sla_policies` LIKE 'response_hours'")) ? '' : ' AFTER `response_hours`';
                DB::statement('ALTER TABLE `crm_sla_policies` ADD COLUMN `resolution_hours` DECIMAL(8,2) NULL DEFAULT NULL' . $after);
            }

            return;
        }

        // the sqlite of PHPUnit: the portable Schema calls are used here and nowhere else (they throw on the 10.1 connection)
        if (DB::getDriverName() === 'sqlite' && Schema::hasTable(self::TABLE) && ! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->decimal(self::COLUMN, 8, 2)->nullable()->after('response_hours');
            });
        }
    }

    public function down(): void
    {
        if ($this->isMysqlFamily()) {
            if (! empty(DB::select("SHOW TABLES LIKE 'crm_sla_policies'")) && ! empty(DB::select("SHOW COLUMNS FROM `crm_sla_policies` LIKE 'resolution_hours'"))) {
                DB::statement('ALTER TABLE `crm_sla_policies` DROP COLUMN `resolution_hours`');
            }

            return;
        }

        if (DB::getDriverName() === 'sqlite' && Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn(self::COLUMN);
            });
        }
    }

    private function isMysqlFamily(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
