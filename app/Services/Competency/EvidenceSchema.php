<?php

namespace App\Services\Competency;

use App\Support\ColumnExists;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Is the evidence schema there?" - answered portably and never by throwing (Track EV-A, 7 Dec 2026).
 *
 * The common evidence path adds columns and two tables (Docs/capability-intelligence/tracks/2026-12-05/EV-A-core/migration-draft). A code release may reach a database BEFORE that
 * migration runs, and the learner's quiz result, the claim button and the scheduler's projector must keep doing what they did, not fail. So every new write checks here first and,
 * when the schema is not there, does the old thing or nothing.
 *
 * Existence is asked through information_schema on MySQL / MariaDB (Schema::hasTable() throws on live's MariaDB 10.1) and through Laravel's own check on the in-memory test database.
 * Nothing is cached: the answer is one small query and a test (or a migration run in the middle of a request) must see the change.
 */
final class EvidenceSchema
{
    public static function hasTable(string $table): bool
    {
        try {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                return DB::select(
                    'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
                    [$table]
                ) !== [];
            }

            return Schema::hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> every column of the table, or [] when the table is missing or cannot be read */
    public static function columns(string $table): array
    {
        if (! self::hasTable($table)) {
            return [];
        }

        try {
            return array_values(array_map('strval', ColumnExists::all($table)));
        } catch (\Throwable) {
            return [];
        }
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return in_array($column, self::columns($table), true);
    }
}
