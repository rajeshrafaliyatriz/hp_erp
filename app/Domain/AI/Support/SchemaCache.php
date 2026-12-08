<?php

namespace App\Domain\AI\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Table/column existence, asked once per request.
 *
 * The module-scoped AI Stack readers open almost every section by asking whether the
 * table they want exists, because a deployment can be behind on migrations and a
 * section should say "not on this estate" rather than 500. Asked through
 * information_schema (Schema::hasTable() has thrown on this estate's MariaDB 10.1) and
 * memoised, so those probes cost one query per table, not one per section.
 *
 * SQLITE BRANCH (added when EnterpriseBrainCrossReferenceTest's own tenant-
 * validation tests needed a real, non-degraded answer under the PHPUnit
 * sqlite connection — `information_schema` and `DATABASE()` don't exist
 * there, so every call silently returned `false` regardless of whether the
 * table/column actually existed, which is a correct "degrade safely" answer
 * in production but makes testing THIS class's callers impossible — a test
 * could never tell "the code correctly handled a missing table" apart from
 * "the code never got a chance to run its real logic at all"). Purely
 * additive: the MySQL/MariaDB path (what every production estate actually
 * uses) is byte-for-byte unchanged.
 */
class SchemaCache
{
    /** @var array<string, bool> */
    private array $tables = [];

    /** @var array<string, bool> */
    private array $columns = [];

    public function hasTable(string $table): bool
    {
        if (array_key_exists($table, $this->tables)) {
            return $this->tables[$table];
        }

        try {
            if (DB::connection()->getDriverName() === 'sqlite') {
                $exists = DB::selectOne(
                    "SELECT 1 AS c FROM sqlite_master WHERE type = 'table' AND name = ?",
                    [$table]
                ) !== null;
            } else {
                $exists = DB::selectOne(
                    'SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                    [$table]
                )->c > 0;
            }
        } catch (Throwable) {
            $exists = false;
        }

        return $this->tables[$table] = $exists;
    }

    public function hasColumn(string $table, string $column): bool
    {
        $key = $table . '.' . $column;

        if (array_key_exists($key, $this->columns)) {
            return $this->columns[$key];
        }

        try {
            if (DB::connection()->getDriverName() === 'sqlite') {
                $exists = in_array($column, $this->getColumnListing($table), true);
            } else {
                $exists = DB::selectOne(
                    'SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                    [$table, $column]
                )->c > 0;
            }
        } catch (Throwable) {
            $exists = false;
        }

        return $this->columns[$key] = $exists;
    }
    /** @var array<string, array<string>> */
    private array $columnLists = [];

    public function getColumnListing(string $table): array
    {
        if (array_key_exists($table, $this->columnLists)) {
            return $this->columnLists[$table];
        }

        try {
            if (DB::connection()->getDriverName() === 'sqlite') {
                $rows = DB::select("PRAGMA table_info({$table})");
                $listing = array_map(fn ($row) => $row->name, $rows);
            } else {
                $rows = DB::select(
                    'SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?',
                    [$table]
                );
                $listing = array_map(fn($row) => $row->column_name, $rows);
            }
        } catch (Throwable) {
            $listing = [];
        }

        return $this->columnLists[$table] = $listing;
    }
}
