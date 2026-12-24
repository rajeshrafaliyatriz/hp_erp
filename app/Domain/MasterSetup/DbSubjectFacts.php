<?php

namespace App\Domain\MasterSetup;

use App\Services\People\DesignationGrades;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The real source of a person's department (`tbluser.department_id`) and employee category (the answer to the Field settings field whose key is `employee_category`, defined on the
 * employee record). A category exists only for an organisation that has made that field: with no field, nobody has a category and the category level is simply never used.
 *
 * Its second door, `grades()` (the optional `GradeFacts`), gives a person's GRADE: the `level` text of their `org_designation` row, turned into a code of the organisation's own grade list
 * (Master Setup > Designations and grades). `many()` does not read grades and is exactly what it was: the Resolver asks `grades()` only when the area it resolves holds a grade rule, so an
 * organisation with no grade rule pays no extra query and sees no extra word anywhere.
 *
 * A person from another organisation is never returned: every query carries the organisation.
 */
final class DbSubjectFacts implements GradeFacts, SubjectFacts
{
    /** The immutable key Field settings gives the "Employee category" field (the owner's decision of 21 Dec 2026). */
    public const CATEGORY_FIELD_KEY = 'employee_category';

    private const EMPLOYEE_TABLE = 'tbluser';

    /** @var array<int, int|false> */
    private array $categoryField = [];

    public function many(int $tenant, array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($tenant <= 0 || $ids === []) {
            return [];
        }

        $people = DB::table(self::EMPLOYEE_TABLE)->where('sub_institute_id', $tenant)->whereIn('id', $ids)->pluck('department_id', 'id');

        $answers = [];
        $fieldId = $this->categoryFieldId($tenant);
        if ($fieldId !== null && $people->isNotEmpty() && self::hasTable('g2g_custom_field_values')) {
            $answers = DB::table('g2g_custom_field_values')
                ->where('sub_institute_id', $tenant)
                ->where('field_id', $fieldId)
                ->where('record_table', self::EMPLOYEE_TABLE)
                ->whereIn('record_id', $people->keys()->all())
                ->pluck('value', 'record_id')
                ->all();
        }

        $out = [];
        foreach ($people as $id => $department) {
            $category = isset($answers[$id]) ? trim((string) $answers[$id]) : '';
            $out[(int) $id] = [
                'department' => $department !== null && (int) $department > 0 ? (int) $department : null,
                'category' => $category !== '' ? $category : null,
            ];
        }

        return $out;
    }

    /**
     * The grade CODE of each of these people who has one (the optional `GradeFacts` door; `many()` does not read grades).
     *
     * Nobody has a grade until the organisation has saved a grade list: with no list this reads the list and nothing else (`org_designation` is not touched). With a list, a person's grade is the
     * `level` of their FIRST row of `org_designation` that is not deleted (the row the promotion completion also takes: the table has no unique index on the person, so a person can hold two rows
     * and the lowest id is the one that counts), read as the step of the list it names: the grade as people write it (`G2`, `g2`, ` G2 `) or the code itself. A `level` that is on no step of the
     * list is no grade, and so is a person with no row: the grade level is simply not asked for them, exactly as for a person with no category. The list is read afresh on every call (a list saved
     * a minute ago is the list used), and only when somebody asks; a person of another organisation is never returned.
     *
     * @param  list<int>  $userIds
     * @return array<int, string>  user id => grade code
     */
    public function grades(int $tenant, array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($tenant <= 0 || $ids === []) {
            return [];
        }

        $steps = app(DesignationGrades::class)->steps($tenant);
        if ($steps === []) {
            return [];
        }

        try {
            $rows = DB::table('org_designation')->where('sub_institute_id', $tenant)->whereIn('user_id', $ids)->whereNull('deleted_at')->orderBy('id')->get(['user_id', 'level']);
        } catch (QueryException $e) {
            // A host that has not made the table has no grades. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }

            return [];
        }

        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            $userId = (int) $row->user_id;
            if (isset($seen[$userId])) {
                continue;   // only the first row of a person counts, even when its grade is on no step of the list
            }
            $seen[$userId] = true;

            $code = DesignationGrades::codeOf($steps, $row->level);
            if ($code !== null) {
                $out[$userId] = $code;
            }
        }

        return $out;
    }

    /** The id of this organisation's "Employee category" field: its own, or one the platform offers and the organisation has not switched off. Null when there is none. */
    public function categoryFieldId(int $tenant): ?int
    {
        if (array_key_exists($tenant, $this->categoryField)) {
            return $this->categoryField[$tenant] === false ? null : $this->categoryField[$tenant];
        }

        $found = false;
        if (self::hasTable('tblcustom_fields')) {
            $candidates = DB::table('tblcustom_fields')
                ->where('table_name', self::EMPLOYEE_TABLE)
                ->where('field_name', self::CATEGORY_FIELD_KEY)
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->where(function ($q) use ($tenant) {
                    $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id');
                })
                ->orderByRaw('sub_institute_id IS NULL')   // the organisation's own field before an offered one
                ->get(['id', 'sub_institute_id']);

            foreach ($candidates as $candidate) {
                $offered = $candidate->sub_institute_id === null;
                if ($offered && self::hasTable('g2g_field_org_state')) {
                    $enabled = DB::table('g2g_field_org_state')->where('field_id', $candidate->id)->where('sub_institute_id', $tenant)->value('enabled');
                    if ($enabled !== null && (int) $enabled === 0) {
                        continue;
                    }
                }
                $found = (int) $candidate->id;
                break;
            }
        }

        $this->categoryField[$tenant] = $found;

        return $found === false ? null : $found;
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }

    /** information_schema directly (Schema::hasTable() has thrown on live's MariaDB 10.1 in earlier sessions' notes); sqlite, the PHPUnit database, has none. */
    private static function hasTable(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
}
