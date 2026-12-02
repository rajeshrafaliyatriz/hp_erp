<?php

namespace App\Domain\Geo;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The body of every "add the place columns to <table>" migration (Docs/agentic-crm/briefs/GEO-CONTRACT.md). One file per table calls this with the entity name, so the
 * eight files cannot drift apart; the columns, their types and the indexes come from GeoSchema.
 *
 * ADDITIVE and guarded: a column or index that is already there is left alone (a literal SHOW COLUMNS / SHOW INDEX, the form that works on dev MariaDB 10.11 and on live 10.1.48),
 * and a missing table does nothing. No foreign key. down() drops the geo columns of GeoSchema. None of those names was on any of the eight tables on the dev database when this was written
 * (read with SHOW COLUMNS, 1 Dec 2026; crm_leads already has postal_code, which is why GeoSchema does not list it for that table); the same check is repeated on live before its step.
 */
final class GeoColumnsMigration
{
    public static function up(string $entity): void
    {
        $table = GeoSchema::table($entity);
        if (! Schema::hasTable($table)) {
            return;
        }
        $definitions = GeoSchema::definitions($entity);

        if (self::isMysql()) {
            foreach ($definitions as $column => $definition) {
                if (empty(DB::select("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'"))) {
                    DB::statement("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
                }
            }
            foreach (GeoSchema::indexed($entity) as $column) {
                $name = self::indexName($table, $column);
                if (empty(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = '{$name}'"))) {
                    DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$name}` (`{$column}`)");
                }
            }

            return;
        }

        // sqlite (the PHPUnit database): the portable calls.
        Schema::table($table, function (Blueprint $t) use ($table, $definitions) {
            foreach ($definitions as $column => $definition) {
                if (Schema::hasColumn($table, $column)) {
                    continue;
                }
                if (str_starts_with($definition, 'CHAR(2)')) {
                    $t->string($column, 2)->nullable();
                } elseif (str_starts_with($definition, 'INT UNSIGNED')) {
                    $t->unsignedInteger($column)->nullable();
                } elseif (preg_match('/^VARCHAR\((\d+)\)/', $definition, $m)) {
                    $t->string($column, (int) $m[1])->nullable();
                } else {
                    $t->string($column)->nullable();
                }
            }
        });
        foreach (GeoSchema::indexed($entity) as $column) {
            $name = self::indexName($table, $column);
            if (! in_array($name, array_column(Schema::getIndexes($table), 'name'), true)) {
                Schema::table($table, fn (Blueprint $t) => $t->index($column, $name));
            }
        }
    }

    public static function down(string $entity): void
    {
        $table = GeoSchema::table($entity);
        if (! Schema::hasTable($table)) {
            return;
        }
        $columns = array_keys(GeoSchema::definitions($entity));

        if (self::isMysql()) {
            foreach (GeoSchema::indexed($entity) as $column) {
                $name = self::indexName($table, $column);
                if (! empty(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = '{$name}'"))) {
                    DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$name}`");
                }
            }
            foreach ($columns as $column) {
                if (! empty(DB::select("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'"))) {
                    DB::statement("ALTER TABLE `{$table}` DROP COLUMN `{$column}`");
                }
            }

            return;
        }

        foreach (GeoSchema::indexed($entity) as $column) {
            $name = self::indexName($table, $column);
            if (in_array($name, array_column(Schema::getIndexes($table), 'name'), true)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
            }
        }
        $present = array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c)));
        if ($present !== []) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($present));
        }
    }

    public static function indexName(string $table, string $column): string
    {
        return 'geo_' . $table . '_' . preg_replace('/_id$/', '', $column) . '_idx';
    }

    private static function isMysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
}
