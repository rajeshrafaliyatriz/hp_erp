<?php

namespace App\Domain\EmployeeRecord;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Has this host run the Employee record migrations yet?" - the ONE helper that asks the database whether a table, a column or an index exists.
 *
 * The three `2027_01_27_1002*` migrations reach a host one file at a time, and the code that uses them reaches it separately. Between the two, every reader must answer with an empty
 * list and every writer with one plain refusal (409 "This feature is not ready on this server yet."), never with a database error. Both the migrations and the code ask here.
 *
 *   MySQL / MariaDB   information_schema, never Schema::hasTable / hasColumn: live is MariaDB 10.1, where those throw (docs/agentic-crm/DB-RULES.md). The three `...Exists()` methods always ask
 *                     the database, so a migration that runs twice in one process sees its own first run. The `has...()` questions the code asks on every request are remembered for
 *                     the life of the process (a PHP request): a migration run in the middle of a request is not a case worth a query per call.
 *   sqlite            Schema::hasTable / hasColumn and sqlite_master, never remembered: PHPUnit rebuilds the schema for every test.
 */
final class RecordSchema
{
    public const EMERGENCY_CONTACTS = 'employee_emergency_contacts';

    public const RESPONSIBILITIES = 'employee_responsibilities';

    /** @var array<string, bool> */
    private static array $memo = [];

    public static function tableExists(string $table): bool
    {
        if (self::sqlite()) {
            return Schema::hasTable($table);
        }

        return DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        ) !== [];
    }

    public static function columnExists(string $table, string $column): bool
    {
        if (self::sqlite()) {
            return Schema::hasTable($table) && Schema::hasColumn($table, $column);
        }

        return DB::select(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [$table, $column]
        ) !== [];
    }

    public static function indexExists(string $table, string $index): bool
    {
        if (self::sqlite()) {
            return DB::select("SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ? LIMIT 1", [$table, $index]) !== [];
        }

        return DB::select(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $index]
        ) !== [];
    }

    /** Can this host keep emergency contacts yet? */
    public static function hasEmergencyContacts(): bool
    {
        return self::remember('t:' . self::EMERGENCY_CONTACTS, fn (): bool => self::tableExists(self::EMERGENCY_CONTACTS));
    }

    /** Can this host keep responsibilities yet? */
    public static function hasResponsibilities(): bool
    {
        return self::remember('t:' . self::RESPONSIBILITIES, fn (): bool => self::tableExists(self::RESPONSIBILITIES));
    }

    /** Does this host have the levels of responsibility (reference data older than this feature, so normally yes)? */
    public static function hasLevels(): bool
    {
        return self::remember('t:s_level_responsibility', fn (): bool => self::tableExists('s_level_responsibility'));
    }

    /** Does `tbluser` have its `country_code` column on this host yet? */
    public static function hasCountryCode(): bool
    {
        return self::remember('c:tbluser.country_code', fn (): bool => self::columnExists('tbluser', 'country_code'));
    }

    /** Does this host have a table (a table of another feature that a reader joins to: learning, credentials, the document library, mobility)? Asked once per process on MariaDB. */
    public static function hasTable(string $table): bool
    {
        return self::remember('t:' . $table, fn (): bool => self::tableExists($table));
    }

    /** Does this host have a column of a table of another feature? Asked once per process on MariaDB. */
    public static function hasColumn(string $table, string $column): bool
    {
        return self::remember('c:' . $table . '.' . $column, fn (): bool => self::columnExists($table, $column));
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
