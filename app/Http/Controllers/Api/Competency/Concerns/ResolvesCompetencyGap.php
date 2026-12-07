<?php

namespace App\Http\Controllers\Api\Competency\Concerns;

use App\Services\Competency\EngineEvidence;
use App\Services\Competency\EngineRules;
use App\Services\Competency\EngineSwitches;
use App\Services\Competency\ProficiencyService;
use App\Support\Competency\UsableCompetencies;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE COMPARISON: what a role REQUIRES against what a person has MEASURED.
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────────
 *
 * `CompetencyGapController` implemented this and got it right. Then
 * `DevelopmentPlanController::gaps()` answered the same question a second time
 * from a different source - `s_user_skill_jobrole` against `s_skill_matrix`,
 * matched by NAME - and got it wrong in the way that matters most:
 *
 *     $currentLevel = $held ? (int) $held->skill_level : 0;
 *
 * An unmeasured item scored as ZERO. Measured on live, that turned **3,328 of
 * 3,873 gap rows (85.9%) into shortfalls nobody had assessed**, and made 55 of
 * 164 development plans display a person failing every requirement when the
 * truth was that nobody had ever rated them.
 *
 * So the rule lives here, once, and both controllers call it. A second
 * implementation is a second answer, and the one that drifts is the one nobody
 * tested.
 *
 * ── WHAT IT WILL NOT DO ────────────────────────────────────────────────────
 *
 * NO ARITHMETIC ON LEVELS. Every level comes from `ProficiencyService::rollUp`,
 * the one named roll-up. This trait compares two numbers and classifies the
 * result; it never computes one.
 *
 * UNMEASURED IS NEITHER ZERO NOR PASS. It is its own state with its own count.
 * Calling it zero asserts a shortfall nobody measured; calling it met asserts a
 * pass nobody earned.
 *
 * ── THE THREE SWITCHES (FO1a-c, 5 Dec 2026) ─────────────────────────────────
 *
 * Three per-organisation switches (EngineSwitches, stored in s_competency_settings,
 * scope `engine`, ALL OFF until an organisation turns one on) make this comparison
 * stop calling three things "met" that are not: a requirement nobody gave a level
 * (no_target_is_not_met), a competency rated only by the person themselves
 * (self_rating_is_unverified) and a rating older than N days (stale_after_days).
 * What each means and which wins is written once, in EngineRules.
 *
 * WITH EVERY SWITCH OFF NOTHING IN THIS FILE CHANGES AN ANSWER. The comparison below
 * is the original, moved unchanged to competencyGapAsMeasured() / the original lines
 * of employeesBelowRequired(); the switches are read afterwards and, when none is on, the
 * original answer is returned as it came - same keys, same values, no new key
 * (tests/Feature/EngineOffIsUnchangedTest.php runs the frozen copy of the old trait
 * beside this one and demands identical JSON). When one is on, the states are applied
 * on top, new keys are added, and every existing key keeps its name.
 */
trait ResolvesCompetencyGap
{
    /**
     * Required vs measured for one person against one job role.
     *
     * Returns the exact shape `CompetencyGapController` has always returned, so
     * that endpoint's payload is unchanged by the extraction:
     *
     *   competencies[]              one row per requirement, with its state
     *   mandatory_below_required[]  the SECOND number - see below
     *   coverage{}                  how much of the requirement was measurable
     *
     * ── WHEN A SWITCH IS ON (organisation by organisation; none is, today) ──
     *
     * New keys appear: on every row `no_target`, `self_rated_only`, `newest_rated_at`,
     * `stale`; in `coverage` `competencies_no_target`, `competencies_unverified`,
     * `competencies_stale`; and a top-level `engine` naming the switches in force.
     * `state` may then also be:
     *
     *   no_target   (a) a requirement with no level (NULL or 0), whether anyone is rated or not; `gap` is null
     *   unverified  (b) rated, and every rating behind the level is the person's own; `gap` is null
     *   stale       (c) the newest rating behind the level is more than N calendar days old; `gap` is null
     *
     * `met` and `gap` then mean a verified, recent reading with a real target. `coverage.competencies_unmeasured`
     * counts rows whose state is `unmeasured` (a no-level requirement nobody rated is `no_target` now).
     * `mandatory_below_required` is deliberately NOT changed: it is a safety list and keeps listing every
     * mandatory item rated below the bar, whoever rated it and however long ago. `required_proficiency`
     * keeps its value (0 = no target). Rules and precedence: EngineRules.
     *
     * @return array{competencies: array, mandatory_below_required: array, coverage: array}
     */
    protected function competencyGapFor(int $subInstituteId, int $userId, int $jobroleId): array
    {
        $gap = $this->competencyGapAsMeasured($subInstituteId, $userId, $jobroleId);

        if ($gap['competencies'] === []) {
            return $gap;
        }

        // Read AFTER the comparison, and only to decide whether to touch its answer. A switch that cannot be read is off.
        $switches = app(EngineSwitches::class)->for($subInstituteId);

        if (!EngineRules::anyOn($switches)) {
            return $gap;
        }

        return $this->withEngineStates($gap, $subInstituteId, $userId, $switches);
    }

    /**
     * The gap report's states on top of the comparison, for an organisation that has turned a switch on.
     *
     * @param  array{competencies: array, mandatory_below_required: array, coverage: array}  $gap  competencyGapAsMeasured()'s answer
     * @param  array<string, bool|int>  $switches
     */
    private function withEngineStates(array $gap, int $subInstituteId, int $userId, array $switches): array
    {
        $today = EngineRules::today();
        $facts = app(EngineEvidence::class)->load(
            $subInstituteId,
            [$userId],
            array_map(fn ($row) => (int) $row['competency_id'], $gap['competencies'])
        )[$userId] ?? [];

        $counts = [EngineRules::UNMEASURED => 0, EngineRules::NO_TARGET => 0, EngineRules::UNVERIFIED => 0, EngineRules::STALE => 0];

        foreach ($gap['competencies'] as $i => $row) {
            $fact = $facts[(int) $row['competency_id']] ?? null;
            $selfOnly = $row['measured_level'] !== null && (bool) ($fact['self_only'] ?? false);
            $newest = $fact['newest'] ?? null;
            $required = (int) $row['required_proficiency'];          // 0 = no target (NULL or 0)

            $state = EngineRules::classify($required, $row['measured_level'], $selfOnly, $newest, $switches, $today);

            $row['state'] = $state;
            $row['gap'] = $state === EngineRules::GAP ? $row['gap'] : null;
            $row['no_target'] = $required <= 0;
            $row['self_rated_only'] = $selfOnly;
            $row['newest_rated_at'] = $newest;
            $row['stale'] = EngineRules::isStale($newest, (int) $switches[EngineSwitches::STALE_DAYS], $today);

            if (isset($counts[$state])) {
                $counts[$state]++;
            }
            $gap['competencies'][$i] = $row;
        }

        $gap['coverage']['competencies_unmeasured'] = $counts[EngineRules::UNMEASURED];
        $gap['coverage']['competencies_no_target'] = $counts[EngineRules::NO_TARGET];
        $gap['coverage']['competencies_unverified'] = $counts[EngineRules::UNVERIFIED];
        $gap['coverage']['competencies_stale'] = $counts[EngineRules::STALE];
        $gap['engine'] = $switches;

        return $gap;
    }

    /**
     * THE COMPARISON AS IT HAS ALWAYS BEEN MADE - moved here unchanged from competencyGapFor(), which now decides whether a switch
     * touches its answer. Do not edit this body to change what a state means: that belongs in EngineRules.
     *
     * @return array{competencies: array, mandatory_below_required: array, coverage: array}
     */
    private function competencyGapAsMeasured(int $subInstituteId, int $userId, int $jobroleId): array
    {
        // Resolved BY KEY. The job role's name is read for display and never
        // used to match - that is the defect this whole chain removed.
        // FO11: a competency that is archived (and, while the organisation's approval gate is ON, one that is not approved) is not a requirement anyone is measured against. The rows
        // stay in `jobrole_competency_map` and the person's ratings stay where they are; they count again on restore. Nothing hidden = the query below exactly as it always was.
        $required = UsableCompetencies::scope(
            DB::table('jobrole_competency_map as m')
                ->join('competency as c', 'c.id', '=', 'm.competency_id')
                ->where('m.sub_institute_id', $subInstituteId)
                ->where('m.jobrole_id', $jobroleId)
                ->orderBy('c.name'),
            $subInstituteId,
            'm.competency_id'
        )->get(['m.competency_id', 'm.required_proficiency', 'm.is_mandatory', 'c.name', 'c.code']);

        if ($required->isEmpty()) {
            return [
                'competencies'             => [],
                'mandatory_below_required' => [],
                'coverage'                 => ['competencies_required' => 0, 'competencies_unmeasured' => 0],
            ];
        }

        /*
         * Resolved through the container rather than constructor injection so
         * any controller can use this trait without changing its signature.
         * ProficiencyService holds no per-request state, so the two paths give
         * the same instance the same answer.
         */
        $levels = app(ProficiencyService::class)
            ->rollUp($subInstituteId, $userId, $required->pluck('competency_id')->all());

        $competencies    = [];
        $mandatoryBelow  = [];
        $unmeasuredCount = 0;

        foreach ($required as $req) {
            $roll  = $levels[$req->competency_id] ?? null;
            $level = $roll['level'] ?? null;

            // Three states, kept apart on purpose.
            $state = match (true) {
                $level === null                             => 'unmeasured',
                $level >= (float) $req->required_proficiency => 'met',
                default                                     => 'gap',
            };

            if ($state === 'unmeasured') {
                $unmeasuredCount++;
            }

            $competencies[] = [
                'competency_id'        => (int) $req->competency_id,
                'competency_name'      => $req->name,     // display only
                'competency_code'      => $req->code,
                'required_proficiency' => (int) $req->required_proficiency,
                'is_mandatory'         => (bool) $req->is_mandatory,
                'measured_level'       => $level,          // NULL means unmeasured
                'state'                => $state,
                // A gap is only meaningful where something was measured.
                'gap'                  => $state === 'gap'
                    ? round((float) $req->required_proficiency - $level, 2)
                    : null,
                'coverage'             => $roll['coverage'] ?? 0.0,
            ];

            /*
             * THE SECOND NUMBER: mandatory ITEMS below required, not
             * competencies. An average can sit above the bar while an item
             * inside it does not, and for a regulated customer that distinction
             * is the whole product.
             */
            if ($req->is_mandatory) {
                foreach ($roll['items'] ?? [] as $item) {
                    if (!$item['measured']) {
                        continue;    // unmeasured is not a shortfall
                    }
                    if ($item['rating'] < (int) $req->required_proficiency) {
                        $mandatoryBelow[] = [
                            'competency_id'   => (int) $req->competency_id,
                            'competency_name' => $req->name,
                            'kasba_item_id'   => $item['kasba_item_id'],
                            'kasba_type'      => $item['kasba_type'],
                            'item_label'      => $item['item_label'],
                            'rating'          => $item['rating'],
                            'required'        => (int) $req->required_proficiency,
                        ];
                    }
                }
            }
        }

        return [
            'competencies'             => $competencies,
            'mandatory_below_required' => $mandatoryBelow,
            // Reported, never inferred from the absence of a gap.
            'coverage' => [
                'competencies_required'   => $required->count(),
                'competencies_unmeasured' => $unmeasuredCount,
            ],
        ];
    }

    /**
     * The job role a development plan or profile row names, resolved to an id.
     *
     * A plan stores `jobrole` as TEXT. 159 of 164 live plans name exactly one
     * role in their tenant, 5 name several, 0 name none. The same rule this
     * work applies at every ambiguous join holds here:
     *
     *     EXACTLY ONE MATCH RESOLVES; ANYTHING ELSE RETURNS NULL.
     *
     * Picking one of several same-named roles would attach a person's gap
     * report to a role they may not hold, which is worse than reporting nothing.
     *
     * Prefers `jobrole_id` where the caller already has it - the migration adds
     * that column precisely so this lookup stops being needed over time.
     */
    protected function resolveJobroleIdByName(int $subInstituteId, ?string $name): ?int
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        $ids = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $subInstituteId)
            ->where('jobrole', $name)
            ->whereNull('deleted_at')
            ->limit(2)                       // two is enough to know it is ambiguous
            ->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    /**
     * Everyone in this organisation who is BELOW the level their role requires
     * on any of the given competencies.
     *
     * ── WHY THIS BELONGS HERE ───────────────────────────────────────────────
     *
     * The product could answer "what is this person's gap" and could not answer
     * "who has a gap in this". Every consumer of jobrole_competency_map is
     * single-subject or a bare count, so an admin building a course to close a
     * capability gap had no way to find the people who have it - while the
     * course-competency picker's own label promised exactly that: "This is what
     * lets it be suggested to someone with a matching gap."
     *
     * It sits in this trait, beside competencyGapFor(), rather than in a new
     * class. The header of this file records that a SECOND implementation of
     * this comparison once produced an 85.9% wrong-answer rate; the states,
     * the required-level source and the unmeasured rule are shared here by
     * construction.
     *
     * ── THE THREE RULES IT KEEPS ────────────────────────────────────────────
     *
     * 1. UNMEASURED IS NOT A GAP. Someone nobody has assessed is not behind -
     *    they are unknown. Treating absence as a shortfall is the documented
     *    defect that turned 3,328 of 3,873 live gap rows into shortfalls nobody
     *    had assessed. They are returned separately so the caller can offer them
     *    deliberately rather than silently.
     * 2. A REQUIREMENT WITH NO LEVEL IS NOT A BAR. required_proficiency is
     *    nullable, and competencyGapFor casts it with (float) so NULL becomes
     *    0.0 and everything passes. Here a null requirement is skipped outright
     *    rather than silently satisfied.
     * 3. THE ROLE COMES FROM BOTH COLUMNS. jobtitle_id and allocated_standards
     *    disagree for real employees; the SQL COALESCE below is the same
     *    resolution ResolvesEmployeeJobRole applies in PHP.
     *
     * @param  list<int>  $competencyIds
     * @return array{below: array<int,array<string,mixed>>, unmeasured: array<int,array<string,mixed>>}
     */
    protected function employeesBelowRequired(int $subInstituteId, array $competencyIds): array
    {
        $competencyIds = array_values(array_filter(array_map('intval', $competencyIds)));

        if ($competencyIds === []) {
            return ['below' => [], 'unmeasured' => []];
        }

        // FO11: nobody is "below" a competency that is archived (or, with the approval gate ON, not approved): it is no longer a bar. Nothing hidden = the list as it came.
        $competencyIds = array_values(array_diff($competencyIds, UsableCompetencies::hiddenIds($subInstituteId, $competencyIds)));

        if ($competencyIds === []) {
            return ['below' => [], 'unmeasured' => []];
        }

        /*
         * Everyone whose ROLE requires one of these competencies.
         *
         * Somebody the course would genuinely help but whose role does not list
         * the competency is invisible here, and deliberately so: there is no
         * other table stating a per-person target, so including them would mean
         * inventing a bar to judge them against.
         */
        $people = DB::table('tbluser as u')
            ->join('jobrole_competency_map as m', function ($j) use ($subInstituteId) {
                $j->on(
                    'm.jobrole_id',
                    '=',
                    DB::raw("COALESCE(NULLIF(u.jobtitle_id, 0), NULLIF(SUBSTRING_INDEX(u.allocated_standards, ',', 1), ''))")
                )->where('m.sub_institute_id', '=', $subInstituteId);
            })
            ->leftJoin('s_user_jobrole as r', 'r.id', '=', 'm.jobrole_id')
            ->leftJoin('hrms_departments as d', 'd.id', '=', 'u.department_id')
            ->leftJoin('competency as c', 'c.id', '=', 'm.competency_id')
            ->where('u.sub_institute_id', $subInstituteId)
            ->whereIn('m.competency_id', $competencyIds)
            // A requirement with no level set is not a bar anyone can fall below.
            ->whereNotNull('m.required_proficiency')
            ->get([
                'u.id as user_id', 'u.first_name', 'u.last_name',
                'm.competency_id', 'm.required_proficiency', 'm.is_mandatory',
                'c.name as competency_name', 'r.jobrole', 'd.department',
            ]);

        if ($people->isEmpty()) {
            return ['below' => [], 'unmeasured' => []];
        }

        $levels = app(ProficiencyService::class)->rollUpMany(
            $subInstituteId,
            $people->pluck('user_id')->unique()->map(fn ($id) => (int) $id)->values()->all(),
            $competencyIds
        );

        /*
         * FO1a-c: when an organisation has turned a switch on, the same states the gap report uses decide who is listed. With every switch off only the one read of
         * the settings below runs: no evidence query, no extra key.
         */
        $switches = app(EngineSwitches::class)->for($subInstituteId);
        $engine = EngineRules::anyOn($switches);
        $facts = $engine
            ? app(EngineEvidence::class)->load($subInstituteId, $people->pluck('user_id')->unique()->map(fn ($id) => (int) $id)->values()->all(), $competencyIds)
            : [];
        $today = EngineRules::today();
        $unreliable = [];

        $below = [];
        $unmeasured = [];

        foreach ($people as $row) {
            $userId = (int) $row->user_id;
            $cid = (int) $row->competency_id;
            $level = $levels[$userId][$cid]['level'] ?? null;

            $entry = [
                'user_id' => $userId,
                'name' => trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')),
                'department' => $row->department,
                'jobrole' => $row->jobrole,
                'competency_id' => $cid,
                'competency_name' => $row->competency_name,
                'required_proficiency' => (int) $row->required_proficiency,
                'is_mandatory' => (bool) $row->is_mandatory,
                'measured_level' => $level,
                'coverage' => $levels[$userId][$cid]['coverage'] ?? 0.0,
            ];

            if ($engine) {
                $fact = $facts[$userId][$cid] ?? null;
                $state = EngineRules::classify(
                    (int) $row->required_proficiency,
                    $level,
                    $level !== null && (bool) ($fact['self_only'] ?? false),
                    $fact['newest'] ?? null,
                    $switches,
                    $today
                );

                if ($state === EngineRules::UNMEASURED) {
                    $unmeasured[] = $entry;
                } elseif ($state === EngineRules::GAP) {
                    $entry['gap'] = round((float) $row->required_proficiency - $level, 2);
                    $below[] = $entry;
                } elseif ($state === EngineRules::UNVERIFIED || $state === EngineRules::STALE) {
                    $unreliable[] = $entry + ['state' => $state];
                }
                // met, and no_target (a bar of 0): nobody to list

                continue;
            }

            if ($level === null) {
                $unmeasured[] = $entry;
                continue;
            }

            if ($level < (float) $row->required_proficiency) {
                $entry['gap'] = round((float) $row->required_proficiency - $level, 2);
                $below[] = $entry;
            }
        }

        // Largest shortfall first: the people the course would help most.
        usort($below, fn ($a, $b) => $b['gap'] <=> $a['gap']);

        // `unreliable` (rated, but only by the person or too long ago to act on) exists only while a switch is on; each entry carries its `state`.
        return ['below' => $below, 'unmeasured' => $unmeasured] + ($engine ? ['unreliable' => $unreliable] : []);
    }
}
