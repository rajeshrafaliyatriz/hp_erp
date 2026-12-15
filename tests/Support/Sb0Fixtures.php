<?php

namespace Tests\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Helpers for the two CHARACTERISATION test files of the old approval engines (track S0 of the Workflows and Schedules "Stage B", 15 Dec 2026):
 * `Tests\Feature\Platform\ApprovalEngineCharacterisationTest` and `Tests\Feature\Leave\LeaveApprovalCharacterisationTest`.
 *
 * Everything here is test-only and invents nothing about the product. It does three things the in-memory sqlite database cannot do by itself:
 *
 *   1. THE MARIADB DIALECT SHIM. The hourly sweeps (`ApprovalEngine::escalateOverdue()`, `LeaveApprovalWorkflow::escalateOverdue()`) compare a step's `pending_since` with
 *      `DATE_SUB(?, INTERVAL <column> HOUR)`, which sqlite cannot parse (the existing WS-022 test says so and stops one level below the sweep). The recorded decision builds the
 *      approver's name with `CONCAT_WS`, which sqlite 3.39 does not have. The shim swaps the connection's PDO for one that rewrites exactly that one `DATE_SUB` shape into the sqlite
 *      equivalent (`datetime(?, '-' || <column> || ' hours')`, the same instant, the same "<=" comparison on 'Y-m-d H:i:s' strings) and registers `CONCAT_WS`. The product's SQL
 *      is not touched; only what the test database is asked is translated. Consequence, stated in the report: the sweeps are pinned on sqlite with this translation, not on MariaDB.
 *   2. THE LEAVE TABLES the old leave engine reads (a hand-built `hrms_emp_leaves` with the columns the service touches, and the real migrations of the settings and step tables).
 *   3. A frozen clock and a snapshot of a table, so "changes nothing" can be asserted on every column.
 *
 * It is used next to `Tests\Feature\Platform\BuildsPlatformFixWorld`, whose names (`T`, `T2`, `step()`, `chain()`, `person()`) it does not reuse: everything here starts with `sb0`.
 */
trait Sb0Fixtures
{
    /** The instant every sb0 test starts at. */
    protected const SB0_T0 = '2026-12-15 09:00:00';

    /** Freeze the clock. @return Carbon the frozen instant */
    protected function sb0Freeze(string $at = self::SB0_T0): Carbon
    {
        Carbon::setTestNow($at);

        return Carbon::now();
    }

    /** Move the frozen clock to T0 plus some minutes. */
    protected function sb0MinutesAfterT0(int $minutes): Carbon
    {
        Carbon::setTestNow(Carbon::parse(self::SB0_T0)->addMinutes($minutes));

        return Carbon::now();
    }

    /** Move the frozen clock to T0 plus some hours. */
    protected function sb0HoursAfterT0(int $hours): Carbon
    {
        return $this->sb0MinutesAfterT0($hours * 60);
    }

    /** The clock as the database stores it. */
    protected function sb0Stamp(int $minutesAfterT0 = 0): string
    {
        return Carbon::parse(self::SB0_T0)->addMinutes($minutesAfterT0)->format('Y-m-d H:i:s');
    }

    /**
     * Replace the connection's PDO with one that speaks the two MariaDB things the sweeps and the decision need. Call BEFORE any table is built (an in-memory database lives and
     * dies with its connection).
     */
    protected function sb0InstallMariaDbShims(): void
    {
        $pdo = new class ('sqlite::memory:') extends \PDO {
            /** The one DATE_SUB shape the product writes: `DATE_SUB(?, INTERVAL <column> HOUR)`. */
            public static function translate(string $sql): string
            {
                return preg_replace('/DATE_SUB\(\s*\?\s*,\s*INTERVAL\s+([A-Za-z_][A-Za-z0-9_.]*)\s+HOUR\s*\)/i', 'datetime(?, \'-\' || $1 || \' hours\')', $sql) ?? $sql;
            }

            #[\ReturnTypeWillChange]
            public function prepare($query, $options = [])
            {
                return parent::prepare(self::translate($query), $options);
            }

            #[\ReturnTypeWillChange]
            public function exec($statement)
            {
                return parent::exec(self::translate($statement));
            }
        };

        // the options Laravel's own connector gives every PDO
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_CASE, \PDO::CASE_NATURAL);
        $pdo->setAttribute(\PDO::ATTR_ORACLE_NULLS, \PDO::NULL_NATURAL);
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, false);
        $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);

        if (config('database.connections.sqlite.foreign_key_constraints')) {
            $pdo->exec('pragma foreign_keys = ON');
        }

        // MariaDB's CONCAT_WS skips NULLs and keeps empty strings.
        $pdo->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$parts) => implode((string) $separator, array_filter($parts, fn ($part) => $part !== null)), -1);

        DB::connection()->setPdo($pdo);
        DB::connection()->setReadPdo($pdo);
    }

    /**
     * The leave engine's tables on top of `buildPlatformFixWorld()`: the real migrations of the workflow settings and of the approval steps (create + the two alterations, plus the
     * `decision` column of the repair migration), a
     * hand-built `hrms_emp_leaves` with exactly the columns the service reads, and the `department_id` the condition context asks `tbluser` for.
     */
    protected function sb0BuildLeaveWorld(): void
    {
        Schema::table('tbluser', function ($table) {
            $table->unsignedBigInteger('department_id')->nullable();
        });

        Schema::create('hrms_emp_leaves', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('leave_type_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->decimal('chargeable_days', 8, 2)->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        foreach ([
            '2026_07_25_100100_create_hrms_leave_workflow_settings_table',
            '2026_09_05_190000_create_hrms_leave_approval_steps_table',
            '2026_09_26_100000_add_platform_chain_columns_to_leave_approval_steps',
            '2026_09_26_100100_add_reminder_and_named_approver_columns_to_leave_steps',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        // `decision` comes from 2026_09_05_200000_repair_leave_approval_steps, whose backfill is a MariaDB join-update that sqlite cannot run; only its one column is added here.
        Schema::table('hrms_leave_approval_steps', function ($table) {
            $table->string('decision', 20)->nullable();
        });
    }

    /** A person of an organisation (no role, no token), for the names a decision records and the named-person steps. @param  array<string, mixed>  $over */
    protected function sb0User(string $first = 'Sb0Meera', string $last = 'Iyer', int $tenant = 1, array $over = []): int
    {
        return (int) DB::table('tbluser')->insertGetId($over + [
            'user_name' => 'sb0_' . uniqid(), 'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $tenant, 'status' => 1,
        ]);
    }

    /** Every row of a table, in id order, as arrays: the "before" and "after" of an assertion that nothing changed. @return list<array<string, mixed>> */
    protected function sb0Dump(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** The rows of one subject's approval steps in `g2g_platform_approval_steps`, in step order. @return list<array<string, mixed>> */
    protected function sb0EngineRows(string $subjectType, int $subjectId): array
    {
        return DB::table('g2g_platform_approval_steps')->where('subject_type', $subjectType)->where('subject_id', $subjectId)->orderBy('step_order')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** The rows of one leave request's approval steps in `hrms_leave_approval_steps`, in step order. @return list<array<string, mixed>> */
    protected function sb0LeaveRows(int $leaveId): array
    {
        return DB::table('hrms_leave_approval_steps')->where('leave_id', $leaveId)->orderBy('step_order')->get()->map(fn ($row) => (array) $row)->all();
    }
}
