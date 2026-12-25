<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Services\Competency\EngineRules;
use App\Services\Competency\EngineStates;
use App\Services\Competency\ProficiencyService;
use App\Support\ColumnExists;
use App\Support\Competency\UsableCompetencies;
use App\Support\OrgLocations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE 9-BOX'S SECOND AXIS. (G-FLOW-26's single illustration, corrected 2026-08-11)
 *
 * The diagnosis said: "this product's 9-box has performance on one axis and
 * nothing to put on the other, because performance has never been able to read a
 * capability measurement." **That was true when written and is no longer.**
 *
 *   performance axis .... s_performance_reviews.manager_rating, 8 rated
 *   capability axis ..... ProficiencyService over jobrole_competency_map, 23 rows
 *   the join ............ THIS FILE. It was the only piece missing.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * TWO DECISIONS THAT KEEP THE GRID HONEST.
 *
 * 1. UNMEASURED IS NOT A BOX. An employee with no capability measurement does not
 *    belong at the bottom of the grid - that would assert a low capability nobody
 *    assessed. They are returned with `capability = null` and `box = null`, and
 *    counted separately. **The whole point of ProficiencyService's null is lost
 *    the moment a grid coerces it to a position.**
 *
 * 2. THE AXES ARE NOT THE SAME SCALE AND ARE NOT RESCALED TO MATCH. Performance
 *    is a 1-5 rating a manager typed; capability is a weighted roll-up of KASBA
 *    items. Both are banded into low/medium/high by their OWN thresholds, and the
 *    band boundaries are returned with the data so a reader can see what produced
 *    a position rather than trusting the box.
 * ─────────────────────────────────────────────────────────────────────────────
 */
class NineBoxController extends Controller
{
    use ResolvesApiIdentity;
    // The ONE role resolver. tbluser has TWO role columns that disagree for
    // some employees; reading either directly puts this grid on a different
    // role from the gap engine for exactly those people.
    use ResolvesEmployeeJobRole;

    /** Performance is a 1-5 manager rating. */
    private const PERF_BANDS = ['low' => 2.5, 'medium' => 3.5];

    /** Capability is ProficiencyService's weighted level, same 1-5 space. */
    private const CAP_BANDS = ['low' => 2.5, 'medium' => 3.5];

    public function __construct(private ProficiencyService $proficiency)
    {
    }

    public function index(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $tenant = $identity['sub_institute_id'];

        // "Rating from: Selected cycle" (UI rework, 25 Dec 2026): an optional `cycle_id` reads each person's rating from THAT cycle's review instead of their latest rated review. It is
        // ignored on a database whose reviews carry no cycle column, and a cycle of another organisation matches no review of this one (the reviews are read for this organisation only).
        $cycleId = (int) $request->input('cycle_id', 0);
        $inCycle = $cycleId > 0 && ColumnExists::has('s_performance_reviews', 'cycle_id');

        // Most recent rated review per employee. A person with three reviews is
        // one point on the grid, not three.
        $reviews = DB::table('s_performance_reviews')
            ->where('sub_institute_id', $tenant)
            ->whereNotNull('manager_rating')
            // A review that was removed (soft-deleted) places nobody on the grid. Read only where the table has the column (ColumnExists, never Schema::hasColumn: it throws on MariaDB 10.1).
            ->when(ColumnExists::has('s_performance_reviews', 'deleted_at'), fn ($query) => $query->whereNull('deleted_at'))
            ->when($inCycle, fn ($query) => $query->where('cycle_id', $cycleId))
            ->orderByDesc('id')
            ->get(['user_id', 'manager_rating', 'overall_rating', 'potential_rating']);

        $latest = [];
        foreach ($reviews as $r) {
            $latest[(int) $r->user_id] ??= $r;
        }

        if ($latest === []) {
            return response()->json(['status' => 1, 'data' => [
                'employees' => [], 'grid' => [], 'unplaced' => 0,
                'bands' => ['performance' => self::PERF_BANDS, 'capability' => self::CAP_BANDS],
                'note' => $inCycle
                    ? 'No rated performance reviews in this review cycle, so there is no grid to draw.'
                    : 'No rated performance reviews in this organisation, so there is no grid to draw.',
            ]]);
        }

        $userIds = array_keys($latest);

        // Each employee's job role, then that role's required competencies. The same read gives each person's name (T-B22, 24 Dec 2026): tbluser is read for THIS organisation only,
        // because a review row can name a person of another organisation, and that person's name is not this organisation's to be told.
        // Where each person works (UI rework, 25 Dec 2026, for the 9-Box filters): the department column and the centre column are read only when THIS database has them (ColumnExists, never
        // Schema::hasColumn, which throws on the live MariaDB 10.1; the centre columns behind OrgLocations::ready()), so a host that is ahead of its schema answers the same grid with nulls.
        $hasDepartment = ColumnExists::has('tbluser', 'department_id');
        $hasCenters = OrgLocations::ready();
        $userColumns = array_merge(
            ['id', 'jobtitle_id', 'allocated_standards', 'first_name', 'last_name'],
            $hasDepartment ? ['department_id'] : [],
            $hasCenters ? ['location_id'] : []
        );

        $roleRows = DB::table('tbluser')
            ->whereIn('id', $userIds)
            ->where('sub_institute_id', $tenant)
            ->get($userColumns);

        // jobRoleFromUserRow's sibling: resolve per already-loaded row rather
        // than re-querying tbluser once per employee.
        $roles = [];
        $names = [];
        $departmentOf = [];
        $centerOf = [];
        foreach ($roleRows as $row) {
            $roles[(int) $row->id] = $this->resolveJobRoleId($row);
            $names[(int) $row->id] = $this->displayNameOf($row->first_name ?? null, $row->last_name ?? null);
            $departmentOf[(int) $row->id] = (int) ($row->department_id ?? 0) ?: null;
            $centerOf[(int) $row->id] = (int) ($row->location_id ?? 0) ?: null;
        }

        $departmentNames = $this->departmentNames((int) $tenant, array_values(array_filter($departmentOf)));
        $roleNames = $this->jobRoleNames((int) $tenant, array_values(array_filter(array_map('intval', $roles))));
        $centerNames = $hasCenters ? OrgLocations::namesByIds((int) $tenant, array_values(array_filter($centerOf))) : [];

        $employees = [];
        $grid = [];
        $unplaced = 0;

        // FO1d: null (every switch off) = the axis below exactly as it has always been drawn; otherwise a level that rests only on the person's own ratings and would
        // pass, or that is older than the window, is left out of the mean - it is not proof of where they are (EngineRules decides; a self-rated shortfall stays in, DEC23).
        $engineStates = app(EngineStates::class);
        $switches = $engineStates->switchesIfOn((int) $tenant);
        $today = EngineRules::today();
        // FO11: the competencies that do not count, read ONCE for the whole grid rather than once per person
        $hiddenCompetencies = UsableCompetencies::hiddenIds((int) $tenant);

        foreach ($userIds as $uid) {
            $roleId = (int) ($roles[$uid] ?? 0);

            // FO11: an archived competency (or, with the approval gate ON, one that is not approved) is not part of the capability axis; nothing hidden = the query exactly as it was.
            $competencyIds = $roleId > 0
                ? UsableCompetencies::scope(
                    DB::table('jobrole_competency_map')
                        ->where('jobrole_id', $roleId)
                        ->where('sub_institute_id', $tenant),
                    (int) $tenant,
                    'competency_id',
                    $hiddenCompetencies
                )->pluck('competency_id')->map(fn ($v) => (int) $v)->all()
                : [];

            // THE ONE NAMED ROLL-UP. Not recomputed here.
            $capability = null;
            $left = [EngineRules::UNVERIFIED => 0, EngineRules::STALE => 0];
            if ($competencyIds !== []) {
                $rollUp = $this->proficiency->rollUp($tenant, $uid, $competencyIds);
                $perCompetency = array_map(fn ($c) => $c['level'] ?? null, $rollUp);

                if ($switches !== null) {
                    $targets = DB::table('jobrole_competency_map')
                        ->where('jobrole_id', $roleId)
                        ->where('sub_institute_id', $tenant)
                        ->pluck('required_proficiency', 'competency_id');
                    $facts = $engineStates->factsFor((int) $tenant, [$uid], $competencyIds)[$uid] ?? [];

                    foreach ($perCompetency as $cid => $level) {
                        if ($level === null) {
                            continue;
                        }
                        $required = $targets[$cid] ?? null;
                        $state = $engineStates->state($required === null ? null : (int) $required, (float) $level, $facts[$cid] ?? null, $switches, $today);
                        if (isset($left[$state])) {
                            $left[$state]++;
                            $perCompetency[$cid] = null;
                        }
                    }
                }

                $levels = array_values(array_filter(
                    $perCompetency,
                    fn ($l) => $l !== null
                ));
                // Unmeasured competencies are EXCLUDED, never counted as zero -
                // the same rule ProficiencyService applies one level down.
                $capability = $levels === [] ? null : round(array_sum($levels) / count($levels), 2);
            }

            $performance = (float) $latest[$uid]->manager_rating;
            $box = $capability === null ? null
                : $this->band($performance, self::PERF_BANDS) . ':' . $this->band($capability, self::CAP_BANDS);

            if ($box === null) {
                $unplaced++;
            } else {
                $grid[$box] = ($grid[$box] ?? 0) + 1;
            }

            $employees[] = [
                'user_id'     => $uid,
                'name'        => $names[$uid] ?? null,   // NULL means no usable name (or not this organisation's person), never '' and never the id
                'performance' => $performance,
                'capability'  => $capability,        // NULL means unmeasured, never 0
                'box'         => $box,               // NULL means unplaceable, not bottom-left
                'competencies_required' => count($competencyIds),
                // Where the person works, for the Department / Center / Role filters of the screen. Every key is always there; NULL means this database has no such column, the person has
                // none, or the person is not this organisation's (never an id with no name beside it).
                'department_id' => $departmentOf[$uid] ?? null,
                'department'    => isset($departmentOf[$uid]) ? ($departmentNames[$departmentOf[$uid]] ?? null) : null,
                'jobrole'       => $roleId > 0 ? ($roleNames[$roleId] ?? null) : null,
                'center_id'     => $centerOf[$uid] ?? null,
                'center'        => isset($centerOf[$uid]) ? ($centerNames[$centerOf[$uid]] ?? null) : null,
            ] + ($switches === null ? [] : [
                // only while a switch is on: the readings left out of the capability axis, and why
                'competencies_unverified' => $left[EngineRules::UNVERIFIED],
                'competencies_stale'      => $left[EngineRules::STALE],
            ]);
        }

        return response()->json(['status' => 1, 'data' => [
            'employees' => $employees,
            'grid'      => $grid,
            // Reported, never hidden: an employee absent from the grid is a
            // measurement gap, and a grid that silently drops people overstates
            // how much of the workforce it describes.
            'unplaced'  => $unplaced,
            'placed'    => count($employees) - $unplaced,
            'bands'     => ['performance' => self::PERF_BANDS, 'capability' => self::CAP_BANDS],
        ] + ($switches === null ? [] : ['engine' => $switches])]);
    }

    /**
     * A person's first and last name as one line: trimmed and single-spaced. Null when there is nothing usable, so the screen falls back to its own words; never an empty string, never an id and
     * never the login name (which can be an e-mail address).
     */
    private function displayNameOf(mixed $first, mixed $last): ?string
    {
        $joined = (is_scalar($first) ? (string) $first : '') . ' ' . (is_scalar($last) ? (string) $last : '');
        $name = trim((string) (preg_replace('/\s+/u', ' ', $joined) ?? preg_replace('/\s+/', ' ', $joined)));

        return $name === '' ? null : $name;
    }

    /**
     * Department names by id, for the people on the grid. Read for this organisation only where the department master carries the organisation, and not at all (an empty list, so every
     * name is null) on a database without the master: the grid never fails because a label could not be found.
     *
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    private function departmentNames(int $tenant, array $ids): array
    {
        if ($ids === [] || ! Schema::hasTable('hrms_departments') || ! ColumnExists::has('hrms_departments', 'department')) {
            return [];
        }

        $query = DB::table('hrms_departments')->whereIn('id', array_values(array_unique($ids)));

        if (ColumnExists::has('hrms_departments', 'sub_institute_id')) {
            $query->where('sub_institute_id', $tenant);
        }

        $names = [];
        foreach ($query->get(['id', 'department']) as $row) {
            $name = trim((string) $row->department);
            if ($name !== '') {
                $names[(int) $row->id] = $name;
            }
        }

        return $names;
    }

    /**
     * Job role names by id (the roles the capability axis was worked out against), for this organisation only.
     *
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    private function jobRoleNames(int $tenant, array $ids): array
    {
        if ($ids === [] || ! Schema::hasTable('s_user_jobrole')) {
            return [];
        }

        $names = [];
        foreach (DB::table('s_user_jobrole')->where('sub_institute_id', $tenant)->whereIn('id', array_values(array_unique($ids)))->get(['id', 'jobrole']) as $row) {
            $name = trim((string) $row->jobrole);
            if ($name !== '') {
                $names[(int) $row->id] = $name;
            }
        }

        return $names;
    }

    private function band(float $value, array $bands): string
    {
        if ($value < $bands['low']) return 'low';
        if ($value < $bands['medium']) return 'medium';
        return 'high';
    }
}
