<?php

namespace App\Services\Attendance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Has this host run the Shift / Attendance / Schedule migrations yet?"
 *
 * The code and the four `2027_01_23_10*` migrations reach a host separately (the rollout is one
 * migration file at a time, dev first, then db3). Between the two, every touched controller has to
 * keep working exactly as it did before. This is the one question they ask.
 *
 *   MySQL / MariaDB   information_schema, never Schema::hasTable / hasColumn: live is MariaDB 10.1,
 *                     where those throw. The answer is cached for the life of the process (a PHP
 *                     request): a migration run mid-request is not a case worth a query per call.
 *   sqlite            Schema::hasTable / hasColumn, uncached: PHPUnit rebuilds the schema per test.
 */
final class ShiftSchema
{
    /** @var array<string, bool> */
    private static array $memo = [];

    public static function hasTable(string $table): bool
    {
        return self::remember('t:' . $table, function () use ($table): bool {
            if (self::sqlite()) {
                return Schema::hasTable($table);
            }

            return DB::select(
                'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
                [$table]
            ) !== [];
        });
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return self::remember('c:' . $table . '.' . $column, function () use ($table, $column): bool {
            if (self::sqlite()) {
                return Schema::hasTable($table) && Schema::hasColumn($table, $column);
            }

            return DB::select(
                'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
                [$table, $column]
            ) !== [];
        });
    }

    /**
     * True when the one writer can do its whole job here: the weekly-pattern table, the history table
     * and the roster columns it writes all exist. False means "behave as before the merge".
     */
    public static function ready(): bool
    {
        return self::hasTable('hrms_shift_days')
            && self::hasTable('hrms_shift_assignments')
            && self::hasColumn('tbluser', 'monday')
            && self::hasColumn('tbluser', 'saturday_in_date');
    }

    /** Only tests: forget what was answered. */
    public static function flush(): void
    {
        self::$memo = [];
    }

    private static function remember(string $key, \Closure $resolve): bool
    {
        if (self::sqlite()) {
            return $resolve();
        }

        return self::$memo[$key] ??= $resolve();
    }

    private static function sqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }
}
