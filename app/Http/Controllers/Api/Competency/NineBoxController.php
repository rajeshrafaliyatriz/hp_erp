<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Services\Competency\EngineRules;
use App\Services\Competency\EngineStates;
use App\Services\Competency\ProficiencyService;
use App\Support\Competency\UsableCompetencies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

        // Most recent rated review per employee. A person with three reviews is
        // one point on the grid, not three.
        $reviews = DB::table('s_performance_reviews')
            ->where('sub_institute_id', $tenant)
            ->whereNotNull('manager_rating')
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
                'note' => 'No rated performance reviews in this organisation, so there is no grid to draw.',
            ]]);
        }

        $userIds = array_keys($latest);

        // Each employee's job role, then that role's required competencies. The same read gives each person's name (T-B22, 24 Dec 2026): tbluser is read for THIS organisation only,
        // because a review row can name a person of another organisation, and that person's name is not this organisation's to be told.
        $roleRows = DB::table('tbluser')
            ->whereIn('id', $userIds)
            ->where('sub_institute_id', $tenant)
            ->get(['id', 'jobtitle_id', 'allocated_standards', 'first_name', 'last_name']);

        // jobRoleFromUserRow's sibling: resolve per already-loaded row rather
        // than re-querying tbluser once per employee.
        $roles = [];
        $names = [];
        foreach ($roleRows as $row) {
            $roles[(int) $row->id] = $this->resolveJobRoleId($row);
            $names[(int) $row->id] = $this->displayNameOf($row->first_name ?? null, $row->last_name ?? null);
        }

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

    private function band(float $value, array $bands): string
    {
        if ($value < $bands['low']) return 'low';
        if ($value < $bands['medium']) return 'medium';
        return 'high';
    }
}
