<?php

namespace App\Services\People;

use App\Domain\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * THE GRADE OF ONE PERSON, as the Employee Directory reads and writes it (S1, 30 Dec 2026, item D of the week plan).
 *
 * WHERE A GRADE LIVES. There is no grade column on `tbluser` and none is added: a person's grade is the `level` text of their FIRST non-deleted `org_designation` row (one row per person, `user_id`), turned
 * into a step of the organisation's ladder (`DesignationGrades`, Master Setup > Designations and grades) by `DesignationGrades::codeOf`. That is exactly what the readers do: `DbSubjectFacts::grades` hands it to
 * the Master Setup resolver, so Probation and notice can differ by grade, and nothing else reads a grade today. The two writers before this one store the grade's WORDS ("G2"), not its code, and so does this one:
 * `HireTerms::designationAndGrade` (an accepted offer) and a promotion. A later rewording of a step stops matching rows written before it, which already holds for every existing row.
 *
 * WHAT THIS CHANGES, AND WHAT IT DOES NOT. `set` writes the `level` of ONE person's first row (or inserts the row the way `HireTerms` does) and nothing else: not the designation words, not another person's row,
 * not `tbluser`. A step that is not on the organisation's ladder today is refused, so a client cannot invent one. A person who already holds that step is left alone (no write, no audit entry). `current` reads
 * the same first row, so the screen shows what the readers will see.
 *
 * ONE PERSON, ONE ROW, EVEN WITH TWO CLICKS AT ONCE. `org_designation` has no unique index on `user_id`, so two saves racing could each find "no row" and each insert one. `set` therefore takes a row lock on the
 * person's `tbluser` row first (the way the Employee record's level and responsibilities do) and only then looks for the grade row; run it inside the caller's transaction, as `apply` does.
 */
final class EmployeeGrade
{
    public const TABLE = 'org_designation';

    /** The words some imported rows hold in `level` instead of nothing: no grade. */
    private const NOT_A_GRADE = 'null';

    public function __construct(private readonly ?DesignationGrades $grades = null)
    {
    }

    /** Whether this host has the table the grade lives in. */
    public static function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * What the person holds now: the code of the ladder step their `level` names (null when it names none) and the text on the row (null when there is none). A text with no step is a grade nobody put on
     * the list: the screen says so instead of hiding it.
     *
     * @return array{code: ?string, text: ?string}
     */
    public function current(int $tenant, int $employeeId): array
    {
        if ($tenant <= 0 || $employeeId <= 0 || ! self::ready()) {
            return ['code' => null, 'text' => null];
        }

        $level = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)->where('user_id', $employeeId)->whereNull('deleted_at')
            ->orderBy('id')->value('level');

        return ['code' => DesignationGrades::codeOf($this->ladder()->steps($tenant), $level), 'text' => self::textOf($level)];
    }

    /**
     * Give the person this step of the organisation's ladder, or no grade (`$code` null or empty). RUN INSIDE A TRANSACTION (`apply` does).
     *
     * @return array{changed: bool, before: ?string, after: ?string} `before` and `after` are the grade as people read it: the step's words, or the text that was on the row when it names no step
     *
     * @throws InvalidArgumentException a step that is not on the ladder, a person who is not in this organisation, or a host with no table
     */
    public function set(int $tenant, int $employeeId, ?string $code): array
    {
        $steps = $this->ladder()->steps($tenant);
        $code = $code === null ? null : trim($code);
        $code = $code === '' ? null : $code;

        $words = null;
        if ($code !== null) {
            foreach ($steps as $step) {
                if ($step['code'] === $code) {
                    $words = $step['grade'];
                }
            }
            if ($words === null) {
                throw new InvalidArgumentException('That grade is not on your list.');
            }
        }
        if (! self::ready()) {
            throw new InvalidArgumentException('Grades are not available on this server yet.');
        }

        // The person's own row, locked: this is what makes two saves at once leave one grade row.
        if (DB::table('tbluser')->where('id', $employeeId)->where('sub_institute_id', $tenant)->lockForUpdate()->value('id') === null) {
            throw new InvalidArgumentException('Employee not found.');
        }

        $row = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)->where('user_id', $employeeId)->whereNull('deleted_at')
            ->orderBy('id')->first(['id', 'level']);

        $beforeCode = $row ? DesignationGrades::codeOf($steps, $row->level) : null;
        $beforeText = $row ? self::textOf($row->level) : null;
        $before = $beforeCode !== null ? $this->wordsOf($steps, $beforeCode) : $beforeText;

        if ($code === null) {
            if ($beforeText === null) {
                return ['changed' => false, 'before' => $before, 'after' => null];
            }
            DB::table(self::TABLE)->where('id', $row->id)->update(['level' => '', 'updated_at' => now()]);

            return ['changed' => true, 'before' => $before, 'after' => null];
        }

        if ($beforeCode === $code) {
            return ['changed' => false, 'before' => $before, 'after' => $words];
        }

        if ($row) {
            DB::table(self::TABLE)->where('id', $row->id)->update(['level' => $words, 'updated_at' => now()]);
        } else {
            // The columns are NOT NULL on the table: what is not said here is an empty string, as the offer's writer does. `branch` is what a promotion writes.
            DB::table(self::TABLE)->insert([
                'user_id'          => $employeeId,
                'sub_institute_id' => $tenant,
                'designation'      => '',
                'level'            => $words,
                'branch'           => 'Main',
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        }

        return ['changed' => true, 'before' => $before, 'after' => $words];
    }

    /**
     * `set`, in its own transaction (or the caller's, when one is open), with the audit entry written inside it: `employee.grade_changed`, the words before and after. Nothing is written for a save that
     * changes nothing.
     *
     * @return array{changed: bool, before: ?string, after: ?string}
     */
    public function apply(int $tenant, int $actorId, int $employeeId, ?string $code): array
    {
        return DB::transaction(function () use ($tenant, $actorId, $employeeId, $code): array {
            $result = $this->set($tenant, $employeeId, $code);

            if ($result['changed']) {
                Audit::event('employee.grade_changed')
                    ->tenant($tenant)->actor($actorId)->subject('employee', $employeeId)->subjectUser($employeeId)
                    ->change(['grade' => $result['before']], ['grade' => $result['after']])
                    ->write();
            }

            return $result;
        });
    }

    private function ladder(): DesignationGrades
    {
        return $this->grades ?? app(DesignationGrades::class);
    }

    /** The text on a row as people read it: tidied, and nothing for a blank or for the word an import leaves behind. */
    private static function textOf(mixed $level): ?string
    {
        $text = DesignationGrades::tidy($level);

        return $text === null || $text === '' || strtolower($text) === self::NOT_A_GRADE ? null : $text;
    }

    /** @param list<array{code: string, grade: string, designation: ?string}> $steps */
    private function wordsOf(array $steps, string $code): ?string
    {
        foreach ($steps as $step) {
            if ($step['code'] === $code) {
                return $step['grade'];
            }
        }

        return null;
    }
}
