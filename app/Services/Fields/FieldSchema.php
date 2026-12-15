<?php

namespace App\Services\Fields;

use App\Support\ColumnExists;
use Illuminate\Support\Facades\DB;

/**
 * What THIS database has, asked in a way that works on live's MariaDB 10.1 (CONTRACT.md: every read tolerates a new column being absent, because the code can reach a host before
 * its migration does).
 *
 * Remembered per APPLICATION INSTANCE, not in a static: a request pays for each question once, and a test (which gets a fresh application) that creates a table is never answered from
 * a stale memo.
 */
final class FieldSchema
{
    public static function hasTable(string $table): bool
    {
        return self::memo('t:' . $table, static function () use ($table): bool {
            if (DB::getDriverName() === 'sqlite') {
                return DB::select("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1", [$table]) !== [];
            }

            return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
        });
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return self::memo('c:' . $table . '.' . $column, static fn (): bool => self::hasTable($table) && ColumnExists::has($table, $column));
    }

    /** `scope`, `help_text` and `live_key` on the definition table (migration 1). */
    public static function definitionColumns(): bool
    {
        return self::hasColumn('tblcustom_fields', 'scope') && self::hasColumn('tblcustom_fields', 'help_text') && self::hasColumn('tblcustom_fields', 'live_key');
    }

    public static function meta(): bool
    {
        return self::hasTable('g2g_field_meta');
    }

    /** `preset` on the meta table (migration 6). */
    public static function metaPreset(): bool
    {
        return self::hasColumn('g2g_field_meta', 'preset');
    }

    public static function orgState(): bool
    {
        return self::hasTable('g2g_field_org_state');
    }

    /** `is_active` on the choices table (migration 4). */
    public static function optionActive(): bool
    {
        return self::hasColumn('tblfields_data', 'is_active');
    }

    /** Everything the NEW editor writes needs: the three definition columns, the meta table with its preset, the org-state table and the choice flag. */
    public static function editorReady(): bool
    {
        return self::definitionColumns() && self::meta() && self::metaPreset() && self::orgState() && self::optionActive();
    }

    private static function memo(string $key, callable $resolve): bool
    {
        $app = app();

        if (! $app->bound('fields.schema')) {
            $app->instance('fields.schema', new \ArrayObject());
        }

        $store = $app->make('fields.schema');

        if (! isset($store[$key])) {
            $store[$key] = (bool) $resolve();
        }

        return (bool) $store[$key];
    }
}
