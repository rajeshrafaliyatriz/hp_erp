<?php

namespace App\Support\Competency;

use App\Services\Competency\ProficiencyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WHERE A DEVELOPMENT PLAN STARTED, WHERE IT MUST GET TO, AND WHERE IT CAME FROM (PL1; review points #4 and #23, gap GAP19).
 *
 * Gaps are recalculated live and nothing was stored, so when a plan was finished nobody could say what had changed. A plan now also keeps:
 *   - its COMPETENCY (`competency_id`, a column the table has always had; the plan form just never sent it - 161 of 165 plans carry one and not one of them came from a screen),
 *   - the person's STARTING LEVEL on it when the plan was made (`starting_level`, 1.00 - 5.00, NULL = nobody was rated),
 *   - the level the plan must reach, its TARGET (`target_level`, 1 - 5, the role's requirement),
 *   - its SOURCE: manual, gap, career_path or assessment.
 * The three columns are DRAFT-migrated (Docs/capability-intelligence/tracks/2026-12-05/E-pl1/migration-draft/).
 *
 * THE RULES THIS CLASS EXISTS TO KEEP
 *  1. Back end first. The columns may not exist yet (the back end is deployed before the migration, and live waits for the owner's go). `available()` asks for ALL THREE, so a
 *     missing column - or only some of them - reads as "not there yet": nothing here writes, validates, derives or adds a response key, and the controller answers exactly as it did.
 *  2. A key that is not in the request is left alone. An older front end (or any other client) that sends none of the three must not blank what is stored: `given()` returns only
 *     the keys the request carried. On an edit an explicit empty value ('' or null) clears one; on a create, absent and null both mean "not given".
 *  3. The SERVER knows the levels, the form does not. When a plan is made for a person with a competency and the request names no level, the starting level is that person's level
 *     today from the ONE roll-up (ProficiencyService::rollUp - NULL when nothing is rated, never 0) and the target is the person's role requirement for it
 *     (jobrole_competency_map.required_proficiency, NULL when the role has none). A level the request does carry wins. No screen does its own arithmetic.
 *  4. The numbers belong to the pair they were recorded for. When an edit moves the plan to another competency or another person and says nothing about the levels, they are
 *     recorded again for the new pair (or left empty when the engine has none) - never kept beside a competency they do not describe. An unrelated edit keeps them.
 *  5. Tenant. A competency the plan points at must be one of THIS organisation (and not deleted); another organisation's id is refused. A request that merely re-sends the id the
 *     plan already holds is not checked (older plans hold skill-era ids the QF3 resolver reads correctly).
 *  6. Reads name the competency the QF3 way (CompetencyNames: this organisation's competency or skill, by the documented rule) - never another organisation's word, never a blank.
 */
final class PlanOrigin
{
    public const TABLE = 's_competency_development_plans';

    /** The three columns this step adds, in the order the responses list them. */
    public const COLUMNS = ['starting_level', 'target_level', 'source'];

    /** The words a plan's source may hold. Only `manual` has a writer on screen today; the others are for the career-path and assessment steps (PL2, PL3) and other clients. */
    public const SOURCES = ['manual', 'gap', 'career_path', 'assessment'];

    /** The scale: ratings and role requirements are 1..5 (KasbaRatingController, jobrole_competency_map). */
    public const LEVEL_MIN = 1;

    public const LEVEL_MAX = 5;

    /** Are all three columns there? Asked through information_schema on MySQL / MariaDB (Schema::hasColumn() has thrown on live's 10.1). */
    public static function available(): bool
    {
        try {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $marks = implode(', ', array_fill(0, count(self::COLUMNS), '?'));
                $row = DB::selectOne(
                    "SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ({$marks})",
                    [self::TABLE, ...self::COLUMNS]
                );

                return (int) ($row->c ?? 0) === count(self::COLUMNS);
            }

            return Schema::hasColumns(self::TABLE, self::COLUMNS);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The validator rules for the three keys (add them only when available(): while the columns are absent the keys are ignored exactly as before). */
    public static function rules(): array
    {
        return [
            'starting_level' => 'nullable|numeric|min:' . self::LEVEL_MIN . '|max:' . self::LEVEL_MAX,
            'target_level'   => 'nullable|integer|min:' . self::LEVEL_MIN . '|max:' . self::LEVEL_MAX,
            'source'         => 'nullable|in:' . implode(',', self::SOURCES),
        ];
    }

    /** Readable names for the validator's messages. */
    public static function attributes(): array
    {
        return ['starting_level' => 'starting level', 'target_level' => 'target level', 'source' => 'plan source'];
    }

    /**
     * ONLY the keys this request carried, normalised: '' and null both become null ("clear it" on an edit, "not given" on a create), a level is rounded to the 2 places the column holds,
     * the target is a whole number. A key the request does not mention is not in the answer, so it is not touched.
     *
     * @return array<string, int|float|string|null>
     */
    public static function given(Request $request): array
    {
        $given = [];
        foreach (self::COLUMNS as $key) {
            if (! $request->has($key)) {
                continue;
            }
            $value = $request->input($key);
            if (is_string($value)) {
                $value = trim($value);
            }
            if ($value === null || $value === '') {
                $given[$key] = null;

                continue;
            }
            $given[$key] = match ($key) {
                'starting_level' => round((float) $value, 2),
                'target_level'   => (int) $value,
                default          => (string) $value,
            };
        }

        return $given;
    }

    /** Is this id a competency of THIS organisation that has not been deleted? (Archived ones count: archiving is the library's business, not this check's.) */
    public static function competencyIsThisOrganisations(int $tenant, int $competencyId): bool
    {
        return DB::table('competency')
            ->where('id', $competencyId)
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * What the engine knows about a person on a competency, TODAY: their level from the one roll-up, and what their role requires of it.
     * Either may be null: nobody rated them (never 0), or the role has no requirement for it. The caller has already checked the person belongs to $tenant.
     *
     * Only a number that really is a competency of this organisation is measured. Older plans hold skill-era ids (tenant 1's 160 seeded plans do), and the competency that happens to share
     * their number would be measured instead - a confident answer about the wrong thing - so the same QF3 rule that names a saved id decides here too ($savedAt = when the id was saved:
     * now for a new choice, the plan's created_at for an id it already held).
     *
     * @return array{starting_level: ?float, target_level: ?int}
     */
    public static function derive(int $tenant, ?int $userId, ?int $competencyId, ?int $jobroleId, mixed $savedAt = null): array
    {
        $out = ['starting_level' => null, 'target_level' => null];
        if (! $competencyId) {
            return $out;
        }

        $kind = CompetencyNames::lookupMany($tenant, [0 => ['id' => $competencyId, 'saved_at' => $savedAt]])[0]['source'] ?? null;
        if ($kind !== CompetencyNames::FROM_COMPETENCY) {
            return $out;
        }

        if ($userId) {
            $roll = app(ProficiencyService::class)->rollUp($tenant, $userId, [$competencyId]);
            $level = $roll[$competencyId]['level'] ?? null;
            $out['starting_level'] = $level === null ? null : round((float) $level, 2);
        }

        if ($jobroleId) {
            $required = DB::table('jobrole_competency_map')
                ->where('sub_institute_id', $tenant)
                ->where('jobrole_id', $jobroleId)
                ->where('competency_id', $competencyId)
                ->value('required_proficiency');
            $out['target_level'] = ($required !== null && (int) $required >= self::LEVEL_MIN) ? (int) $required : null;
        }

        return $out;
    }

    /**
     * The five keys a plan row adds to the answer, per plan id: the competency's NAME and where that name came from (`competency` or `skill`, QF3), the starting level, the target and the
     * source. Two queries for the whole page of rows. Call it only when available().
     *
     * @param  iterable<object>  $rows  plan rows with id, competency_id, created_at, starting_level, target_level, source
     * @return array<int, array{competency_name: ?string, competency_source: ?string, starting_level: ?float, target_level: ?int, source: ?string}>
     */
    public static function describe(iterable $rows, int $tenant): array
    {
        // read twice below, so a generator would run dry
        $rows = $rows instanceof \Traversable ? iterator_to_array($rows, false) : $rows;
        $refs = [];
        foreach ($rows as $row) {
            $refs[(int) $row->id] = ['id' => $row->competency_id ?? null, 'saved_at' => $row->created_at ?? null];
        }
        $names = CompetencyNames::lookupMany($tenant, $refs);

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $start = $row->starting_level ?? null;
            $target = $row->target_level ?? null;
            $source = $row->source ?? null;
            $out[$id] = [
                'competency_name'   => $names[$id]['name'] ?? null,
                'competency_source' => $names[$id]['source'] ?? null,
                'starting_level'    => ($start === null || $start === '') ? null : round((float) $start, 2),
                'target_level'      => ($target === null || $target === '') ? null : (int) $target,
                'source'            => ($source === null || $source === '') ? null : (string) $source,
            ];
        }

        return $out;
    }
}
