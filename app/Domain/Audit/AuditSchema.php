<?php

namespace App\Domain\Audit;

use Illuminate\Support\Facades\DB;

/**
 * WHICH AUDIT COLUMNS DOES THIS DATABASE HAVE?
 *
 * The code is deployed before a migration is run on a host: live has missed migrations before ("a migration is not a schema"). So every write and every read asks this class
 * first and degrades to the old behaviour (an event with no readable facts) instead of failing the business action.
 *
 * The answer is cached per database CONNECTION OBJECT, so it costs one query per process in production, and in the test suite (a new in-memory database per test, and thousands of
 * events in some tests) one query per test. An earlier version did not cache under test and cost twelve schema queries per event: a test that writes many events timed out.
 *
 * information_schema directly: Schema::hasColumn() throws on live's MariaDB 10.1 (see the migration of the same name).
 */
final class AuditSchema
{
    /** The columns the migration `2027_01_15_090000_extend_g2g_event_for_audit` adds to g2g_event. */
    public const FACT_COLUMNS = [
        'module', 'sub_module', 'tier', 'outcome', 'actor_kind', 'actor_label', 'acting_for_label',
        'subject_label', 'subject_user_id', 'subject_department_id', 'summary', 'data_quality',
    ];

    /** @var array<string, list<string>> */
    private static array $columns = [];

    /** @var array<string, bool> */
    private static array $changeTable = [];

    /** @var array<string, bool> */
    private static array $legacyTable = [];

    /** @return list<string> the fact columns this database has on g2g_event (possibly none) */
    public static function factColumns(): array
    {
        $key = self::key();

        if (isset(self::$columns[$key])) {
            return self::$columns[$key];
        }

        try {
            if (DB::getDriverName() === 'sqlite') {
                $have = array_map(fn ($row) => (string) $row->name, DB::select("PRAGMA table_info('g2g_event')"));
                $present = array_values(array_intersect(self::FACT_COLUMNS, $have));
            } else {
                $marks = implode(',', array_fill(0, count(self::FACT_COLUMNS), '?'));
                $rows = DB::select(
                    'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN (' . $marks . ')',
                    array_merge(['g2g_event'], self::FACT_COLUMNS)
                );
                $present = array_map(fn ($row) => (string) $row->c, $rows);
            }
        } catch (\Throwable) {
            $present = [];
        }

        return self::$columns[$key] = $present;
    }

    public static function hasFacts(): bool
    {
        return in_array('summary', self::factColumns(), true) && in_array('module', self::factColumns(), true);
    }

    public static function hasChangeTable(): bool
    {
        $key = self::key();

        if (isset(self::$changeTable[$key])) {
            return self::$changeTable[$key];
        }

        try {
            if (DB::getDriverName() === 'sqlite') {
                $has = DB::select("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'g2g_audit_change' LIMIT 1") !== [];
            } else {
                $has = DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', ['g2g_audit_change']) !== [];
            }
        } catch (\Throwable) {
            $has = false;
        }

        return self::$changeTable[$key] = $has;
    }

    /** Does this database have the copy of the old audit trails (`g2g_audit_legacy`, migration 2027_01_15_092000)? Without it the audit API behaves exactly as before. */
    public static function hasLegacyTable(): bool
    {
        $key = self::key();

        if (isset(self::$legacyTable[$key])) {
            return self::$legacyTable[$key];
        }

        try {
            if (DB::getDriverName() === 'sqlite') {
                $has = DB::select("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'g2g_audit_legacy' LIMIT 1") !== [];
            } else {
                $has = DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', ['g2g_audit_legacy']) !== [];
            }
        } catch (\Throwable) {
            $has = false;
        }

        return self::$legacyTable[$key] = $has;
    }

    /** Forget what was learned: after a migration in the same process, and in tests that change the schema. */
    public static function flush(): void
    {
        self::$columns = [];
        self::$changeTable = [];
        self::$legacyTable = [];
    }

    /** One answer per connection object: a new in-memory test database is a new object, so it is asked again. */
    private static function key(): string
    {
        try {
            return DB::getDefaultConnection() . '#' . spl_object_id(DB::connection()->getPdo());
        } catch (\Throwable) {
            return (string) DB::getDefaultConnection();
        }
    }
}
