<?php

namespace App\Domain\EmployeeRecord;

use Illuminate\Support\Facades\DB;

/**
 * THE LEVELS OF RESPONSIBILITY (1 to 7) AND WHAT `tbluser.subject_ids` MEANS (CONTRACT 4.3).
 *
 * `s_level_responsibility` is reference data shared by every organisation: 112 rows, one per attribute, sixteen for each of the seven levels. `tbluser.subject_ids` stores a ROW ID of that
 * table, not a level number: the Employee Directory stores `MIN(id)` of the chosen level (1, 17, 33, 49, 65, 81 or 97 on live), the legacy form posted `subject_ids[]` from a multiple select, so a
 * value may also be a comma list ("33,34") or any row id of the level.
 *
 *   read   take the first id of the stored value that exists in the table; its `level` is the person's level and its `guiding_phrase` the level's name.
 *          A value that matches no row is "no level" (null): never an error, never a guess.
 *   write  the LOWEST row id of the level, the same value `EmployeeDirectoryController::referenceData` hands out; null clears it.
 */
final class Levels
{
    public const LOWEST = 1;

    public const HIGHEST = 7;

    /**
     * The levels that exist, by number, with their names. Seven on a host that has the whole table; only the ones that exist otherwise (nothing is made up).
     *
     * @return list<array{number: int, name: string}>
     */
    public static function all(): array
    {
        if (! RecordSchema::hasLevels()) {
            return [];
        }

        $rows = DB::table('s_level_responsibility')
            ->select('level', DB::raw('MIN(guiding_phrase) as guiding_phrase'))
            ->groupBy('level')
            ->get();

        $levels = [];
        foreach ($rows as $row) {
            $number = self::number($row->level);

            if ($number !== null) {
                $levels[$number] = ['number' => $number, 'name' => (string) $row->guiding_phrase];
            }
        }

        ksort($levels);

        return array_values($levels);
    }

    /** The name of a level ("Apply"), or null when the table has no row of that level. */
    public static function name(int $number): ?string
    {
        foreach (self::all() as $level) {
            if ($level['number'] === $number) {
                return $level['name'];
            }
        }

        return null;
    }

    /** The lowest row id of a level: the value that is stored for it. Null when the table has no row of that level. */
    public static function lowestRowId(int $number): ?int
    {
        if (! RecordSchema::hasLevels()) {
            return null;
        }

        $id = DB::table('s_level_responsibility')->where('level', (string) $number)->min('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * The level a stored `subject_ids` value means, or null.
     *
     * @return array{number: int, name: string, essence: ?string}|null
     */
    public static function fromStored(mixed $subjectIds): ?array
    {
        $ids = self::ids($subjectIds);

        if ($ids === [] || ! RecordSchema::hasLevels()) {
            return null;
        }

        $rows = DB::table('s_level_responsibility')->whereIn('id', $ids)->get(['id', 'level', 'guiding_phrase', 'essence_level'])->keyBy('id');

        foreach ($ids as $id) {
            $row = $rows->get($id);
            $number = $row !== null ? self::number($row->level) : null;

            if ($number !== null) {
                return [
                    'number' => $number,
                    'name' => (string) $row->guiding_phrase,
                    'essence' => $row->essence_level !== null && trim((string) $row->essence_level) !== '' ? (string) $row->essence_level : null,
                ];
            }
        }

        return null;
    }

    /**
     * The row ids in a stored value, in the order they were stored: "33" is [33], "33, 34" is [33, 34], "abc" and "" are none.
     *
     * @return list<int>
     */
    public static function ids(mixed $subjectIds): array
    {
        $ids = [];

        foreach (preg_split('/\s*,\s*/', trim((string) $subjectIds), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (ctype_digit($part) && (int) $part > 0) {
                $ids[] = (int) $part;
            }
        }

        return $ids;
    }

    /** "3" is 3; anything that is not a whole level from 1 to 7 is null. */
    private static function number(mixed $level): ?int
    {
        $text = trim((string) $level);

        if (! ctype_digit($text)) {
            return null;
        }

        $number = (int) $text;

        return $number >= self::LOWEST && $number <= self::HIGHEST ? $number : null;
    }
}
