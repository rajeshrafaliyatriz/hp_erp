<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * STEP M0 of the legacy skill migration: THE PREFLIGHT REPORT (L1; audit part 5; 7 Dec 2026). Nothing is written. It answers, before anything is run: are the columns the migration reads on this database, how do the
 * tables of two databases differ (live has missed migrations before, so never trust that one database succeeding says anything about the other), and how many rows are there per organisation.
 *
 * Column lists come from information_schema on MariaDB (the same facts as SHOW COLUMNS; live is 10.1, where Laravel's own column reader throws) and from the schema builder on sqlite (the PHPUnit database).
 */
final class LegacySkillReport
{
    /**
     * The tables and columns the three commands READ (and, for the two new tables, write).
     *
     * @var array<string, list<string>>
     */
    public const EXPECTED = [
        'master_skills' => ['id', 'skill_code', 'skill_type', 'title'],
        's_jobrole' => ['id', 'jobrole', 'type', 'code', 'sector'],
        's_users_skills' => ['id', 'title', 'skill_code', 'catalogue_skill_id', 'sub_institute_id', 'deleted_at'],
        's_user_jobrole' => ['id', 'jobrole', 'sub_institute_id', 'deleted_at'],
        's_user_skill_jobrole' => ['id', 'jobrole_id', 'jobrole', 'skill', 'skill_code', 'type', 'proficiency_level', 'sub_institute_id', 'deleted_at'],
        's_skill_matrix' => ['id', 'user_id', 'sub_institute_id', 'skill_id', 'skill_level', 'deleted_at'],
        'jobrole_competency_map' => ['id', 'sub_institute_id', 'jobrole_id', 'competency_id', 'required_proficiency'],
        'competency' => ['id', 'sub_institute_id', 'code'],
        'competency_kasba_item' => ['id', 'competency_id', 'kasba_type', 'item_id'],
        's_competency_activity_log' => ['id', 'sub_institute_id', 'action', 'description', 'subject_type', 'subject_name'],
    ];

    /**
     * The columns of one table on a named connection: name => type, or null when the table is not there. Read-only.
     *
     * @return array<string, string>|null
     */
    public static function columnsOf(string $connection, string $table): ?array
    {
        $db = DB::connection($connection);
        if (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            $rows = $db->select('SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]);
            $columns = array_column(array_map(fn ($r) => (array) $r, $rows), 'type', 'name');
        } else {
            $columns = array_column($db->getSchemaBuilder()->getColumns($table), 'type', 'name');
        }

        return $columns === [] ? null : $columns;
    }

    /**
     * What is missing here: table => the columns the commands need and this connection does not have ("(table)" when the table itself is not there).
     *
     * @return array<string, list<string>>
     */
    public static function missing(string $connection): array
    {
        $out = [];
        foreach (self::EXPECTED as $table => $needed) {
            $have = self::columnsOf($connection, $table);
            if ($have === null) {
                $out[$table] = ['(table)'];
                continue;
            }
            $gone = array_values(array_diff($needed, array_keys($have)));
            if ($gone !== []) {
                $out[$table] = $gone;
            }
        }

        return $out;
    }

    /**
     * How the tables of two connections differ: one line per difference. Empty when they match.
     *
     * @return list<string>
     */
    public static function columnDifferences(string $a, string $b): array
    {
        $lines = [];
        foreach (array_merge(array_keys(self::EXPECTED), [LegacySkillMap::MAP, LegacySkillMap::REFERENCE]) as $table) {
            $x = self::columnsOf($a, $table);
            $y = self::columnsOf($b, $table);
            if ($x === null && $y === null) {
                continue;
            }
            if ($x === null || $y === null) {
                $lines[] = "{$table}: only on " . ($x === null ? $b : $a);
                continue;
            }
            foreach (array_diff_key($x, $y) as $column => $type) {
                $lines[] = "{$table}.{$column}: only on {$a}";
            }
            foreach (array_diff_key($y, $x) as $column => $type) {
                $lines[] = "{$table}.{$column}: only on {$b}";
            }
            foreach (array_intersect_key($x, $y) as $column => $type) {
                if (strtolower($type) !== strtolower($y[$column])) {
                    $lines[] = "{$table}.{$column}: {$a} has {$type}, {$b} has {$y[$column]}";
                }
            }
        }

        return $lines;
    }

    /**
     * The migrations one connection has run and the other has not. Read-only.
     *
     * @return array{0: list<string>, 1: list<string>} only on $a, only on $b
     */
    public static function migrationDifferences(string $a, string $b): array
    {
        $x = DB::connection($a)->table('migrations')->pluck('migration')->all();
        $y = DB::connection($b)->table('migrations')->pluck('migration')->all();

        return [array_values(array_diff($x, $y)), array_values(array_diff($y, $x))];
    }
}
