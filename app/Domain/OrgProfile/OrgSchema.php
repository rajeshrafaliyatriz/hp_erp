<?php

namespace App\Domain\OrgProfile;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Has this host run the Organisation profile migration yet?" - the one helper that asks the database whether the six structured address columns of `org_details` exist.
 *
 * The migration (`2027_01_27_100300_add_structured_registered_address_to_org_details.php`) reaches a host one file at a time and the code that reads and writes the columns reaches
 * it separately. Between the two the profile must keep working exactly as before: the reader parses the old text instead, the writer stores the joined text and leaves the columns alone.
 *
 *   MySQL / MariaDB   information_schema, never Schema::hasColumn: live is MariaDB 10.1 (docs/agentic-crm/DB-RULES.md). Remembered for the life of the process (one PHP request).
 *   sqlite            Schema::hasColumn, never remembered: PHPUnit rebuilds the schema for every test.
 */
final class OrgSchema
{
    public const TABLE = 'org_details';

    /** The six columns, in the order the address is written. */
    public const ADDRESS_COLUMNS = [
        'registered_address_line1',
        'registered_address_line2',
        'registered_city',
        'registered_state',
        'registered_postal_code',
        'registered_country_code',
    ];

    /** @var array<string, bool> */
    private static array $memo = [];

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

    /** Does this host have all six address columns? Fewer than six (a half-run migration) counts as none, so one write never fills some and skips others. */
    public static function hasAddressColumns(): bool
    {
        if (self::sqlite()) {
            return self::probe();
        }

        return self::$memo['address'] ??= self::probe();
    }

    /** Only tests: forget what was answered. */
    public static function flush(): void
    {
        self::$memo = [];
    }

    private static function probe(): bool
    {
        foreach (self::ADDRESS_COLUMNS as $column) {
            if (! self::columnExists(self::TABLE, $column)) {
                return false;
            }
        }

        return true;
    }

    private static function sqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }
}
