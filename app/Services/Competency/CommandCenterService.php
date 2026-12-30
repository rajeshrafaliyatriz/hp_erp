<?php

namespace App\Services\Competency;

use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Services\Dashboard\WorkforceMetricsService;
use App\Support\Competency\UsableRatings;
use App\Support\OrgLocations;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Support\Competency\CertificationCompliance;
use App\Support\Competency\TeamScope;
use App\Support\Competency\UsableCompetencies;

/**
 * Aggregates every metric the Competency Command Center dashboard renders:
 * the six summary tiles, four progress rings, six work queues, the recent
 * activity feed, the assessment-calendar bar and the CAPABILITY HEALTH block.
 *
 * All queries are tenant scoped by sub_institute_id and honour the five
 * command-center filters (Department, Job Role, Location, Business Unit,
 * Job Family). The role-based filters are resolved against s_user_jobrole into
 * a set of matching job roles, which then constrains every competency-domain
 * table (they carry a `jobrole` column).
 *
 * ── CENTERS (docs/organization-structure/PLAN.md) ───────────────────────────
 *
 * A sixth filter, `location_id`, is a CENTER: a real place inside the institute that an employee is assigned to (`tbluser.location_id`). It is deliberately a
 * different key from the old free-text `location` filter (a column on job roles) - reusing it would change what that filter means.
 *
 *   - People-owned records (assessments, certificates, development plans) follow the Center through their `user_id`.
 *   - Definitions (competencies, frameworks, the role library) belong to the whole institute and have no Center; every tile says which kind it is (`scope`).
 *   - "People" is WorkforceMetricsService::activeEmployeeQuery, the one rule the HR dashboard also uses, so a headcount here equals the headcount there.
 *   - Everything reading a center column asks OrgLocations::ready() first; before the migration the filter is ignored and filterOptions() says why.
 *
 * A group administrator who has entered a branch is simply a user of that branch (token exchange), so this dashboard needs no group-specific code: it shows
 * the branch's own figures, and the delegate account (status 0) is not counted as a person.
 */
class CommandCenterService
{
    use ResolvesEmployeeJobRole;

    /** The five filters that narrow by job role. `location_id` (a Center) is NOT one of them - it narrows by person. */
    private const ROLE_FILTERS = ['department_id', 'jobrole', 'location', 'business_unit', 'job_family'];

    /** How many competencies with a gap the block lists (`top_gaps`); `top_gaps_total` beside it is how many there are in all. */
    private const TOP_GAPS_SHOWN = 5;

    /**
     * FO1d (Dashboard part): the two optional arguments are the engine switches and the who-rated-and-when reader. The container supplies both; a caller (or a test) that builds this class
     * by hand with the first two arguments gets the container's, so nothing that constructed it before has to change.
     */
    public function __construct(
        private readonly WorkforceMetricsService $workforce,
        private readonly ProficiencyService $proficiency,
        private readonly ?EngineSwitches $engineSwitches = null,
        private readonly ?EngineEvidence $engineEvidence = null,
    ) {
    }

    /**
     * Build the full dashboard payload.
     *
     * DA4 (7 Dec 2026): `$filters['scope'] = 'my_reports'` narrows every PEOPLE figure to the caller's direct reports (TeamScope), through the same two places the Center filter and the role filters
     * already narrow - the set of people the capability engine is handed, and the person sub-select the people-owned tiles use - so a team's number is the organisation's calculation over fewer
     * people, never a second calculation. It is a VIEW: it grants nothing (the route gate decides who may read this at all). The two figures that are not about people (the definitions tiles and
     * the course-request queue) and the personal queue ("pending my approvals") do not move, and say so through their `scope` word. Without the key everything is exactly as before; the payload's
     * `scope` object only gains `view` and `my_reports_count`.
     */
    public function dashboard(int $subInstituteId, ?int $userId, array $filters): array
    {
        ['roles' => $scopeRoles, 'role_ids' => $scopeRoleIds, 'location_id' => $locationId, 'team_manager_id' => $teamManagerId, 'user_scope' => $userScope]
            = $this->resolveScope($subInstituteId, $userId, $filters);

        $capability = $this->capabilityHealth($subInstituteId, $scopeRoleIds, $locationId, $teamManagerId);
        $roles = $capability['roles'] ?? ['in_use' => 0, 'with_requirements' => 0];

        return [
            'scope'               => $this->scopeMeta($locationId, $capability, $teamManagerId !== null, $this->myReportsCount($subInstituteId, $userId)),
            'summary'             => $this->summary($subInstituteId, $filters, $scopeRoles, $roles, $userScope),
            'progress'            => $this->progress($subInstituteId, $scopeRoles, $roles, $userScope),
            'capability'          => $capability === null ? null : $capability['block'],
            'work_queues'         => $this->workQueues($subInstituteId, $userId, $scopeRoles, $userScope),
            'recent_activity'     => $this->recentActivity($subInstituteId),
            'assessment_calendar' => $this->assessmentCalendar($subInstituteId, $scopeRoles, $userScope),
        ];
    }

    /**
     * Everything the dashboard narrows by, resolved once, from the five role filters, the Center and the DA4 team view.
     *
     * Public so that every other reader of "the same people and roles the dashboard is showing" (the calendar feed, CommandCenterCalendar) narrows through THIS and not through a second
     * copy of the rules. `dashboard()` itself calls it first thing, so what it returns is by definition what the dashboard used.
     *
     * - roles / role_ids: the role filters' result (names narrow the competency-domain tables, ids narrow people); both null = no role filter, which is "everything".
     * - location_id: the Center, or null (also null while OrgLocations is not ready: the filter is then ignored, as it always was).
     * - team_manager_id: the caller's id when `scope=my_reports` was asked (0 for a caller who cannot be identified: nobody), else null.
     * - user_scope: a `tbluser.id` sub-select for the people-owned tables when a Center or the team view is on, else null.
     *
     * @return array{roles:?array<int,string>, role_ids:?array<int,int>, location_id:?int, team_manager_id:?int, user_scope:?Builder}
     */
    public function resolveScope(int $subInstituteId, ?int $userId, array $filters): array
    {
        [$scopeRoles, $scopeRoleIds] = $this->resolveRoleScope($subInstituteId, $filters);

        $locationId = OrgLocations::ready() && ($filters['location_id'] ?? null) !== null
            ? (int) $filters['location_id']
            : null;

        // DA4: a caller who asked for their team but cannot be identified (no user id) has no reports: TeamScope::narrow answers "nobody" for an id that is not positive.
        $teamManagerId = TeamScope::requested($filters['scope'] ?? null) !== null ? max(0, (int) $userId) : null;

        // People-owned records are narrowed to the Center (and, for "my direct reports", to the team) through a sub-select, not a list of ids that could be thousands long.
        // The two compose: a Center chosen while viewing the team means "my reports who work in that Center".
        $userScope = null;
        if ($locationId !== null || $teamManagerId !== null) {
            $scoped = $this->workforce->activeEmployeeQuery($subInstituteId, null, null, $locationId);
            if ($teamManagerId !== null) {
                TeamScope::narrow($scoped, $teamManagerId);
            }
            $userScope = $scoped->select('tbluser.id');
        }

        return [
            'roles'           => $scopeRoles,
            'role_ids'        => $scopeRoleIds,
            'location_id'     => $locationId,
            'team_manager_id' => $teamManagerId,
            'user_scope'      => $userScope,
        ];
    }

    /* ----------------------------------------------------------------- *
     * Role scope
     * ----------------------------------------------------------------- */

    /**
     * What the five role filters select.
     *
     * Role NAMES narrow the competency-domain tables (they carry a text `jobrole`); role IDS narrow people (a person holds a role id). Both are null when no
     * role filter is active, which is "everything", not "nothing".
     *
     * @return array{0:?array<int,string>, 1:?array<int,int>} [scopeRoles, scopeRoleIds]
     */
    private function resolveRoleScope(int $subInstituteId, array $filters): array
    {
        $scopeActive = false;
        foreach (self::ROLE_FILTERS as $key) {
            if (($filters[$key] ?? null) !== null) {
                $scopeActive = true;
            }
        }

        if (!$scopeActive) {
            return [null, null];
        }

        $roleBase = DB::table('s_user_jobrole as jr')
            ->where('jr.sub_institute_id', $subInstituteId)
            ->whereNull('jr.deleted_at');

        if ($filters['department_id'] !== null) {
            $roleBase->where('jr.department_id', (int) $filters['department_id']);
        }
        if ($filters['jobrole'] !== null) {
            $roleBase->where('jr.jobrole', $filters['jobrole']);
        }
        if ($filters['location'] !== null) {
            $roleBase->where('jr.location', $filters['location']);
        }
        if ($filters['business_unit'] !== null) {
            $roleBase->where('jr.industries', $filters['business_unit']);
        }
        if ($filters['job_family'] !== null) {
            $roleBase->where('jr.jobrole_category', $filters['job_family']);
        }

        $rows = $roleBase->get(['jr.id', 'jr.jobrole']);

        return [
            $rows->pluck('jobrole')->filter()->unique()->values()->all(),
            $rows->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    /** Constrain a competency-domain query to the active role scope. */
    private function applyScope($query, ?array $scopeRoles)
    {
        if ($scopeRoles !== null) {
            // Empty scope => the filter matched no roles => return nothing.
            $query->whereIn('jobrole', empty($scopeRoles) ? ['\0__none__'] : $scopeRoles);
        }

        return $query;
    }

    /**
     * Rows of a competency-domain table, narrowed by role and (for people-owned tables only) by Center.
     *
     * $userScope is passed ONLY by callers whose table has a `user_id`: frameworks and competencies belong to the institute and must not be filtered by person.
     *
     * Public so the calendar feed (CommandCenterCalendar) starts from exactly the rows the dashboard's own tiles count.
     */
    public function baseCount(string $table, int $subInstituteId, ?array $scopeRoles, ?Builder $userScope = null)
    {
        $q = DB::table($table)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at');

        if ($userScope !== null) {
            $q->whereIn('user_id', $userScope);
        }

        return $this->applyScope($q, $scopeRoles);
    }

    /* ----------------------------------------------------------------- *
     * Capability health: who can be assessed, who is measured, who has a gap
     * ----------------------------------------------------------------- */

    /**
     * The module's actual question, answered with the one engine.
     *
     * Reads the people, their roles' requirements and their measured levels, then hands them to CapabilityCoverage, which only counts and compares. Levels come
     * from ProficiencyService::rollUpMany and from nowhere else.
     *
     * A failure here must not take the rest of the dashboard down with it: it is logged and the block comes back null, which the screen shows as "could not
     * be measured" rather than as zeros.
     *
     * FO1d (5 Dec 2026): the organisation's EngineSwitches are read here and handed to CapabilityCoverage, with EngineEvidence (who rated what, and when) loaded ONLY when a switch is on. With every
     * switch off the block is exactly what it always was - same keys, same values, same order, no extra query. With one on, the block gains `engine` and its `requirements` gain `unverified`
     * and `stale`; `people`, `top_gaps` and the `evidence` split then follow CapabilityCoverage / EngineRules (an unverified or stale reading is neither met nor a gap).
     *
     * @param  ?array<int,int>  $scopeRoleIds  role filter result (null = no role filter)
     * @param  ?int  $teamManagerId  DA4: when set, the people are the direct reports of this manager (TeamScope) and nobody else; null = the whole organisation, exactly as before
     * @param  bool  $courseless  asked only by courselessTop(): ALSO hand back, under `courseless`, every gap row with the course map that counts only a live course of this organisation. false = the answer is exactly what it always was
     * @return ?array{block: array<string,mixed>, roles: array{in_use:int, with_requirements:int}, people: int, location: ?array{id:int,name:string}}
     */
    private function capabilityHealth(int $sid, ?array $scopeRoleIds, ?int $locationId, ?int $teamManagerId = null, bool $courseless = false): ?array
    {
        try {
            $centersOn = OrgLocations::ready();
            $centers = $centersOn
                ? DB::table('org_locations')
                    ->where('sub_institute_id', $sid)->where('status', 1)->whereNull('deleted_at')
                    ->orderBy('sort_order')->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])->all()
                : [];

            // ALL active people, whatever their Center: the by-Center table compares centers, so it must not shrink when one is chosen.
            // DA4: "my direct reports" narrows this set - the same place the role filters narrow it a few lines below - so the by-Center table then compares the TEAM's centers, and everything
            // computed from $people (the headline counts, the top gaps, the by-Center table, the evidence split) is the organisation's calculation over the team.
            $everyoneQuery = $this->workforce->activeEmployeeQuery($sid);
            if ($teamManagerId !== null) {
                TeamScope::narrow($everyoneQuery, $teamManagerId);
            }
            $rows = $everyoneQuery
                ->get(array_merge(['tbluser.id', 'tbluser.jobtitle_id', 'tbluser.allocated_standards'], $centersOn ? ['tbluser.location_id'] : []));

            $candidates = [];
            foreach ($rows as $row) {
                $candidates[(int) $row->id] = $this->candidateJobRoleIds($row);
            }
            $existingRoles = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $sid)->whereNull('deleted_at')
                ->whereIn('id', collect($candidates)->flatten()->unique()->values()->all() ?: [0])
                ->pluck('id')->map(fn ($id) => (int) $id)->flip();

            $people = [];
            foreach ($rows as $row) {
                $roleId = null;
                foreach ($candidates[(int) $row->id] as $candidate) {
                    if (isset($existingRoles[$candidate])) {
                        $roleId = $candidate;
                        break;
                    }
                }
                if ($scopeRoleIds !== null && ($roleId === null || !in_array($roleId, $scopeRoleIds, true))) {
                    continue;
                }
                $people[] = [
                    'id'        => (int) $row->id,
                    'center_id' => $centersOn && (int) ($row->location_id ?? 0) > 0 ? (int) $row->location_id : null,
                    'role_id'   => $roleId,
                ];
            }

            $roleIds = array_values(array_unique(array_filter(array_column($people, 'role_id'))));
            $requirementsByRole = [];
            $competencyIds = [];
            if ($roleIds !== []) {
                // Same join as ResolvesCompetencyGap::competencyGapFor, so a requirement is the same requirement on every screen.
                // FO11: an archived competency (or, with the approval gate ON, one that is not approved) is not a requirement the Dashboard counts: not in "N requirements", not in the
                // roles that "say what the job needs", not in the top gaps. Nothing hidden = the query exactly as it was.
                $reqs = UsableCompetencies::scope(
                    DB::table('jobrole_competency_map as m')
                        ->join('competency as c', 'c.id', '=', 'm.competency_id')
                        ->where('m.sub_institute_id', $sid)
                        ->whereIn('m.jobrole_id', $roleIds),
                    $sid,
                    'm.competency_id'
                )->get(['m.jobrole_id', 'm.competency_id', 'm.required_proficiency', 'm.is_mandatory', 'c.name']);
                foreach ($reqs as $r) {
                    $requirementsByRole[(int) $r->jobrole_id][] = [
                        'competency_id' => (int) $r->competency_id,
                        'name'          => (string) $r->name,
                        'required'      => $r->required_proficiency !== null ? (int) $r->required_proficiency : null,
                        'mandatory'     => (bool) $r->is_mandatory,
                    ];
                    $competencyIds[(int) $r->competency_id] = true;
                }
            }
            $competencyIds = array_keys($competencyIds);

            $levels = [];
            $assessable = [];
            if ($competencyIds !== []) {
                $assessable = array_values(array_unique(array_map(
                    fn ($p) => $p['id'],
                    array_filter($people, fn ($p) => $p['role_id'] !== null && isset($requirementsByRole[$p['role_id']]))
                )));
                if ($assessable !== []) {
                    foreach ($this->proficiency->rollUpMany($sid, $assessable, $competencyIds) as $uid => $perCompetency) {
                        foreach ($perCompetency as $cid => $figures) {
                            $levels[(int) $uid][(int) $cid] = $figures['level'];
                        }
                    }
                }
            }

            // FO1d: this organisation's three engine switches (EngineSwitches never throws: a missing table or an unreadable value is "all off"). With every switch off NOTHING below differs
            // from before: the evidence reader is not asked, and CapabilityCoverage is handed switches that change nothing. A switch is a memory copy or a saved row, never written here.
            $switches = ($this->engineSwitches ?? app(EngineSwitches::class))->for($sid);
            $engineOn = EngineRules::anyOn($switches);
            $evidence = $engineOn && $assessable !== []
                ? ($this->engineEvidence ?? app(EngineEvidence::class))->load($sid, $assessable, $competencyIds)
                : [];

            // A course counts only while it exists: the map keeps rows for soft-deleted courses.
            $withCourse = $competencyIds === [] ? [] : DB::table('course_competency_map as x')
                ->join('sub_std_map as s', 's.id', '=', 'x.course_id')
                ->where('x.sub_institute_id', $sid)->whereNull('s.deleted_at')
                ->whereIn('x.competency_id', $competencyIds)
                ->pluck('x.competency_id')->map(fn ($id) => (int) $id)->flip()->map(fn () => true)->all();

            $inScope = $locationId === null
                ? $people
                : array_values(array_filter($people, fn ($p) => $p['center_id'] === $locationId));

            // Everybody first: the comparison table and the "N people have no center" notice describe the whole institute, so neither changes (or hides the
            // people a selected center excludes) when a center is chosen.
            // The engine is asked for EVERY gap (no limit) and the block shows the first TOP_GAPS_SHOWN of them, so `top_gaps_total` is the real number of competencies with a gap, not
            // the length of the shortened list. Same order, same rows: the engine sorts before it cuts, so cutting here is what cutting there did.
            $everyone = $this->withGapTotal(CapabilityCoverage::summarise($people, $requirementsByRole, $levels, $centers, $withCourse, PHP_INT_MAX, $evidence, $switches));
            $summary = $locationId === null
                ? $everyone
                : $this->withGapTotal(CapabilityCoverage::summarise($inScope, $requirementsByRole, $levels, $centers, $withCourse, PHP_INT_MAX, $evidence, $switches));
            $summary['diagnostics']['people_without_center'] = $everyone['diagnostics']['people_without_center'];
            $byCenter = $everyone['by_center'];

            $centerName = null;
            if ($locationId !== null) {
                foreach ($centers as $c) {
                    if ($c['id'] === $locationId) {
                        $centerName = $c['name'];
                    }
                }
            }

            // COURSELESS TOP (only when asked): the same people, requirements, levels, evidence and switches, through the same engine once more - with a course map that counts a course only when it
            // is this organisation's own and live (`$withCourse` above is looser: the row must exist and not be deleted, whoever's it is) and with no cut. Pure arithmetic over what is in memory.
            $courselessRows = $courseless
                ? CapabilityCoverage::summarise($people, $requirementsByRole, $levels, $centers, $this->workingCourses($sid, $competencyIds), PHP_INT_MAX, $evidence, $switches)['top_gaps']
                : [];

            return [
                'roles'    => $summary['roles'],
                'people'   => $summary['people']['in_scope'],
                'location' => $locationId !== null ? ['id' => $locationId, 'name' => $centerName] : null,
                'block'    => [
                    'people'       => $summary['people'],
                    'requirements' => $summary['requirements'],
                    'roles'        => $summary['roles'],
                    'by_center'    => $byCenter,
                    'top_gaps'     => $summary['top_gaps'],
                    'top_gaps_total' => $summary['top_gaps_total'],
                    'evidence'     => $this->evidenceQuality($sid, array_column($inScope, 'id'), $engineOn ? $switches : null),
                    'diagnostics'  => $summary['diagnostics'],
                ] + ($engineOn ? ['engine' => $switches] : []),   // FO1d: the only new top-level key, and only when a switch is on (requirements then also gain `unverified` and `stale`)
            ] + ($courseless ? ['courseless' => $courselessRows] : []);
        } catch (\Throwable $e) {
            Log::warning('Capability health block failed: ' . $e->getMessage(), ['sub_institute_id' => $sid]);

            return null;
        }
    }

    /**
     * Cut the engine's full list of gaps to what the block shows and say how many there were before the cut (`top_gaps_total`, the whole number of competencies somebody is below target on).
     *
     * @param  array<string,mixed>  $summary  CapabilityCoverage::summarise() asked with no limit
     * @return array<string,mixed>  the same, with `top_gaps` cut to TOP_GAPS_SHOWN and `top_gaps_total` added
     */
    private function withGapTotal(array $summary): array
    {
        $summary['top_gaps_total'] = count($summary['top_gaps']);
        $summary['top_gaps'] = array_slice($summary['top_gaps'], 0, self::TOP_GAPS_SHOWN);

        return $summary;
    }

    /**
     * THE COMPETENCIES PEOPLE ARE BELOW TARGET ON THAT HAVE NO WORKING COURSE, RANKED - the Dashboard's "Competencies without a course" and its "Add a course".
     *
     * It asks the one capability engine the Dashboard asks (capabilityHealth -> CapabilityCoverage::summarise), over the whole organisation, and keeps the gap rows the dashboard cuts to five.
     * The only thing it decides itself is what "has a course" means: a link counts only when its course exists in `sub_std_map`, belongs to this organisation and is not deleted. So the list
     * is right even before the broken links are repaired (a link to a course that is gone does not hide a real need).
     *
     * Order: the most people below the level first, then a mandatory requirement before an optional one, then the biggest shortfall, then the name. Only competencies somebody is below
     * target on are listed (a competency nobody is measured on has no "who needs it").
     *
     * `total_without_course` is every competency of the organisation that counts (UsableCompetencies) and has no working course, with or without a gap; `without_course_with_gap` is how many of
     * them somebody is below target on (the list before the cut). `roles_needing` is how many live job roles of the organisation list the competency as a requirement.
     *
     * @return ?array{rows: list<array<string,mixed>>, total_without_course:int, without_course_with_gap:int}  null = the capability block could not be measured (logged; the caller says so)
     */
    public function courselessTop(int $sid, int $limit = 20): ?array
    {
        $health = $this->capabilityHealth($sid, null, null, null, true);
        if ($health === null) {
            return null;
        }

        $gaps = array_values(array_filter($health['courseless'], fn (array $row) => $row['has_course'] === false));
        usort($gaps, fn (array $a, array $b) => [$b['people_below'], (int) $b['mandatory'], $b['worst_gap'], mb_strtolower($a['name']), $a['competency_id']]
            <=> [$a['people_below'], (int) $a['mandatory'], $a['worst_gap'], mb_strtolower($b['name']), $b['competency_id']]);

        $shown = array_slice($gaps, 0, max(0, $limit));
        $roles = $shown === [] ? [] : DB::table('jobrole_competency_map as m')
            ->join('s_user_jobrole as r', 'r.id', '=', 'm.jobrole_id')
            ->where('m.sub_institute_id', $sid)->where('r.sub_institute_id', $sid)->whereNull('r.deleted_at')
            ->whereIn('m.competency_id', array_column($shown, 'competency_id'))
            ->groupBy('m.competency_id')
            ->selectRaw('m.competency_id as competency_id, COUNT(DISTINCT m.jobrole_id) as roles')
            ->pluck('roles', 'competency_id')->all();

        $without = UsableCompetencies::scope(
            DB::table('competency as c')->where('c.sub_institute_id', $sid)->whereNull('c.deleted_at')
                ->whereNotExists(function ($q) use ($sid) {
                    $q->select(DB::raw(1))->from('course_competency_map as x')
                        ->join('sub_std_map as s', 's.id', '=', 'x.course_id')
                        ->whereColumn('x.competency_id', 'c.id')
                        ->where('x.sub_institute_id', $sid)->where('s.sub_institute_id', $sid)->whereNull('s.deleted_at');
                }),
            $sid,
            'c.id'
        )->count();

        return [
            'rows' => array_map(fn (array $row) => [
                'competency_id'     => (int) $row['competency_id'],
                'name'              => (string) $row['name'],
                'required'          => $row['required'],
                'mandatory'         => (bool) $row['mandatory'],
                'people_below'      => (int) $row['people_below'],
                'people_unmeasured' => (int) $row['people_unmeasured'],
                'worst_gap'         => (float) $row['worst_gap'],
                'roles_needing'     => (int) ($roles[$row['competency_id']] ?? 0),
            ], $shown),
            'total_without_course'    => (int) $without,
            'without_course_with_gap' => count($gaps),
        ];
    }

    /**
     * The competencies, of these, that have a WORKING course: a link whose course exists in `sub_std_map`, belongs to this organisation and is not deleted. Stricter than the dashboard's own
     * `$withCourse` (the course row must exist and not be deleted, whoever's it is), so a link that crosses organisations never hides a real need.
     *
     * @param  list<int>  $competencyIds
     * @return array<int, true>  competency id => true
     */
    private function workingCourses(int $sid, array $competencyIds): array
    {
        $found = [];
        foreach (array_chunk($competencyIds, 500) as $chunk) {
            $ids = DB::table('course_competency_map as x')
                ->join('sub_std_map as s', 's.id', '=', 'x.course_id')
                ->where('x.sub_institute_id', $sid)->where('s.sub_institute_id', $sid)->whereNull('s.deleted_at')
                ->whereIn('x.competency_id', $chunk)
                ->pluck('x.competency_id');
            foreach ($ids as $id) {
                $found[(int) $id] = true;
            }
        }

        return $found;
    }

    /**
     * How much of the evidence behind these people is somebody's opinion of themselves.
     *
     * A reader seeing "12 gaps" needs to know whether that rests on assessor ratings or on self-ratings; ProficiencyService treats them identically, so the
     * dashboard has to say it. Counted over every rating on record for the people in scope.
     *
     * FO1d: with an engine switch on ($switches handed in, at least one on) the self-rating test is EngineRules::isSelfRating written in SQL, so this second copy of the rule cannot disagree
     * with the engine: the same source lists (EngineRules::SELF_SOURCES / TEST_SOURCES), spelled the way EngineRules reads them (trimmed, lower case, a missing source is ''), and one
     * difference from QF29's SQL - a quiz result (lms_quiz) is a test and never "self", although QuizScoringService stores the learner as its assessor (4 live tenant-6 ratings). With every
     * switch off - or no switches handed in - the SQL below is QF29's, byte for byte, so nobody's number moves until an organisation opts in.
     *
     * @param  list<int>  $userIds
     * @param  ?array<string, bool|int>  $switches  EngineSwitches values; null = none (today's rule)
     * @return array{ratings:int, self_reported:int, assessor_rated:int, last_rated_at:?string}
     */
    private function evidenceQuality(int $sid, array $userIds, ?array $switches = null): array
    {
        if ($userIds === []) {
            return ['ratings' => 0, 'self_reported' => 0, 'assessor_rated' => 0, 'last_rated_at' => null];
        }

        // The one self-rating rule (QF29, and FO1d's engine variant): see selfRatingRule().
        [$selfSql, $selfBindings] = $this->selfRatingRule($switches);

        // X1: a rating marked as test data is not counted as evidence of any kind (it stays on file; see UsableRatings).
        $row = UsableRatings::scope(DB::table('competency_kasba_rating'))
            ->where('sub_institute_id', $sid)
            ->whereIn('user_id', $userIds)
            ->selectRaw("COUNT(*) as total, SUM(CASE WHEN {$selfSql} THEN 1 ELSE 0 END) as self_n, MAX(rated_at) as last_at", $selfBindings)
            ->first();

        $total = (int) ($row->total ?? 0);
        $self = (int) ($row->self_n ?? 0);

        return [
            'ratings'        => $total,
            'self_reported'  => $self,
            'assessor_rated' => $total - $self,
            'last_rated_at'  => $row->last_at ?? null,
        ];
    }

    /**
     * THE ONE "is this rating the person's own opinion of themselves" RULE, as a SQL fragment (the dashboard's evidence split and the analytics' self-rated bars both ask THIS, never a copy).
     *
     * QF29 (gap GAP1): a rating is SELF-reported when its source says so OR when the person who gave it is the person it is about. The second half matters because a
     * rating a person enters about themselves through the HR rating panel is stored with source 'manual' and assessor = that person, and used to be counted as
     * assessor-rated (live tenant 6, 5 Dec 2026: 14 of 80 ratings, so the self-reported share read 11 instead of 25). A rating with no assessor (a quiz, the system)
     * is not self-reported.
     *
     * FO1d: with an engine switch on ($switches handed in, at least one on) the test is EngineRules::isSelfRating written in SQL: the same source lists (EngineRules::SELF_SOURCES / TEST_SOURCES),
     * spelled the way EngineRules reads them (trimmed, lower case, a missing source is ''), and one difference from QF29's SQL - a quiz result (lms_quiz) is a test and never "self". With every
     * switch off - or no switches handed in - the SQL is QF29's, byte for byte, so nobody's number moves until an organisation opts in.
     *
     * The fragment names `source`, `assessor_id` and `user_id` unqualified: use it on a query over `competency_kasba_rating` alone.
     *
     * @param  ?array<string, bool|int>  $switches  EngineSwitches values; null = none (today's rule)
     * @return array{0:string, 1:list<string>} [the SQL, its bindings in order]
     */
    public function selfRatingRule(?array $switches = null): array
    {
        $selfSql = "source IN ('self', 'self_assessment') OR (assessor_id IS NOT NULL AND assessor_id = user_id)";
        $selfBindings = [];

        if ($switches !== null && EngineRules::anyOn($switches)) {
            $source = "LOWER(TRIM(COALESCE(source, '')))";
            $selfSql = $source . ' IN (' . implode(', ', array_fill(0, count(EngineRules::SELF_SOURCES), '?')) . ')'
                . ' OR (' . $source . ' NOT IN (' . implode(', ', array_fill(0, count(EngineRules::TEST_SOURCES), '?')) . ') AND assessor_id IS NOT NULL AND assessor_id = user_id)';
            $selfBindings = [...EngineRules::SELF_SOURCES, ...EngineRules::TEST_SOURCES];
        }

        return [$selfSql, $selfBindings];
    }

    /**
     * selfRatingRule() for one organisation: the engine switches are read exactly as capabilityHealth() reads them (EngineSwitches never throws: a missing table or an unreadable value is
     * "all off") and handed on only when at least one is on, which is what evidenceQuality() is handed. For a reader that is not inside capabilityHealth (the analytics feed).
     *
     * @return array{0:string, 1:list<string>} [the SQL, its bindings in order]
     */
    public function selfRatingSql(int $sid): array
    {
        $switches = ($this->engineSwitches ?? app(EngineSwitches::class))->for($sid);

        return $this->selfRatingRule(EngineRules::anyOn($switches) ? $switches : null);
    }

    /**
     * The people a PEOPLE figure is about, as a `tbluser.id` sub-select: the ACTIVE employees (the one rule the dashboard's capability block starts from, so a leaver's old rows never count),
     * narrowed by the Center and by the team view exactly as resolveScope() narrows `user_scope`, and by the role filter through the role the person holds (narrowToRoleHolders).
     * Unlike `user_scope`, this is never null: with no filter it is simply every active employee.
     *
     * @param  array{role_ids?:?array<int,int>, location_id?:?int, team_manager_id?:?int}  $scope  what resolveScope() returned
     */
    public function scopedPeople(int $sid, array $scope): Builder
    {
        $people = $this->workforce->activeEmployeeQuery($sid, null, null, $scope['location_id'] ?? null);

        if (($scope['team_manager_id'] ?? null) !== null) {
            TeamScope::narrow($people, (int) $scope['team_manager_id']);
        }
        if (($scope['role_ids'] ?? null) !== null) {
            $this->narrowToRoleHolders($people, 'tbluser.id', $sid, $scope['role_ids']);
        }

        return $people->select('tbluser.id');
    }

    /**
     * Keep only the rows whose person holds one of these roles, for a table with no `jobrole` column (lms_assignments) or for the people query itself.
     *
     * The role a person holds is read in the order ResolvesEmployeeJobRole reads it: tbluser.jobtitle_id, else the first number in allocated_standards. An empty list matches nobody (a role
     * filter that matched no role is "nothing", never "everything"). One place: the calendar's learning source and scopedPeople() both come here.
     *
     * @param  string  $userColumn  the column of $q that holds a tbluser id ('a.user_id', 'tbluser.id', ...)
     * @param  array<int,int|string>  $roleIds
     */
    public function narrowToRoleHolders(Builder $q, string $userColumn, int $sid, array $roleIds): Builder
    {
        $ids = array_values(array_map('intval', $roleIds));

        return $q->whereIn($userColumn, function ($sub) use ($sid, $ids) {
            $sub->select('u.id')->from('tbluser as u')->where('u.sub_institute_id', $sid);
            if ($ids === []) {
                $sub->whereRaw('1 = 0');
            } else {
                $sub->whereRaw(
                    'COALESCE(NULLIF(u.jobtitle_id, 0), CAST(u.allocated_standards AS UNSIGNED)) IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
                    $ids
                );
            }
        });
    }

    /**
     * What the filters actually did, so the screen never has to guess.
     *
     * DA4 appends two keys, after the old ones: `view` ('organisation' | 'my_reports' - which people the figures are about) and `my_reports_count` (how many active direct reports the CALLER has,
     * whatever view is on and whatever filters are chosen - it is what decides whether the screen offers the toggle). `names` of the reports are never sent.
     */
    private function scopeMeta(?int $locationId, ?array $capability, bool $teamView = false, int $myReportsCount = 0): array
    {
        $ready = OrgLocations::ready();

        return [
            'centers_ready'     => $ready,
            'location_id'       => $locationId,
            'center'            => $capability['location']['name'] ?? null,
            'people_in_scope'   => $capability['people'] ?? null,
            'filter_applied'    => $locationId !== null,
            'view'              => $teamView ? TeamScope::MY_REPORTS : 'organisation',
            'my_reports_count'  => $myReportsCount,
        ];
    }

    /**
     * How many active people report directly to the caller (DA4). Never throws and never blocks the Dashboard: a caller we cannot identify, or a database whose `tbluser` has no
     * `reporting_manager_id`, has no reports. One COUNT over the same "active person" query every other headcount here is built from.
     */
    private function myReportsCount(int $sid, ?int $userId): int
    {
        if ($userId === null || $userId <= 0) {
            return 0;
        }

        try {
            return TeamScope::count($this->workforce->activeEmployeeQuery($sid), $userId);
        } catch (\Throwable $e) {
            Log::warning('My direct reports count failed: ' . $e->getMessage(), ['sub_institute_id' => $sid]);

            return 0;
        }
    }

    /**
     * Total competencies — FROM `competency`, the table the Library owns.
     *
     * ── WHAT THIS SAID BEFORE, AND WHY IT STOPPED BEING TRUE ────────────────
     *
     *   > "In this ERP a competency IS an approved skill, so this reads the
     *   >  existing s_users_skills catalog rather than a duplicate competency
     *   >  table."
     *
     * That was accurate when it was written and is not any more. The Competency
     * Library was moved onto the `competency` table, and nothing reachable edits
     * `s_users_skills` as a competency catalogue now — so this tile and the
     * screen a user opens from it counted two different populations.
     *
     * The gap is not a rounding difference: for tenant 6 this reported 124 (dev)
     * and 121 (live) while the Library listed 22. Two screens in one module using
     * one word for numbers 5x apart, and the tile was the one users saw first.
     *
     * ── THE FILTERS HAD TO CHANGE SHAPE WITH IT ─────────────────────────────
     *
     * `competency` has no `department_id` — competencies are not departmental,
     * job roles are — so Department now restricts to competencies mapped to a
     * job role in that department, via `jobrole_competency_map`. That is the same
     * question the old filter was reaching for, asked of a table that can answer
     * it. The role-based filters go through the same map, replacing the
     * skill-title match against `s_jobrole_skills`.
     */
    private function competenciesCount(int $sid, array $filters, ?array $scopeRoles): int
    {
        $q = DB::table('competency')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        if ($filters['department_id'] !== null) {
            $q->whereIn('id', function ($sub) use ($sid, $filters) {
                $sub->select('m.competency_id')
                    ->from('jobrole_competency_map as m')
                    ->join('s_user_jobrole as r', 'r.id', '=', 'm.jobrole_id')
                    ->where('m.sub_institute_id', $sid)
                    ->where('r.department_id', (int) $filters['department_id']);
            });
        }

        $roleFilterActive = $filters['jobrole'] !== null || $filters['location'] !== null
            || $filters['business_unit'] !== null || $filters['job_family'] !== null;

        if ($roleFilterActive) {
            // A filter that resolves to no roles must return 0, not everything.
            $roles = ($scopeRoles && count($scopeRoles)) ? $scopeRoles : ['\0__none__'];
            $q->whereIn('id', function ($sub) use ($sid, $roles) {
                $sub->select('m.competency_id')
                    ->from('jobrole_competency_map as m')
                    ->join('s_user_jobrole as r', 'r.id', '=', 'm.jobrole_id')
                    ->where('m.sub_institute_id', $sid)
                    ->whereIn('r.jobrole', $roles);
            });
        }

        return $q->count();
    }

    /* ----------------------------------------------------------------- *
     * Summary tiles
     * ----------------------------------------------------------------- */

    /**
     * `scope` on every tile says what the Center filter does to it: 'institute' = the figure is the same whichever Center is chosen (a definition has no
     * Center), 'center' = it follows the filter. Without it a reader would assume every number moved.
     *
     * @param  array{in_use:int, with_requirements:int}  $roles  roles people actually hold, and how many of them say what the job needs
     */
    private function summary(int $sid, array $filters, ?array $scopeRoles, array $roles, ?Builder $userScope): array
    {
        $competencies = $this->competenciesCount($sid, $filters, $scopeRoles);

        $frameworks = (clone $this->baseCount('s_competency_frameworks', $sid, $scopeRoles))
            ->where('status', 'active')->count();

        $assessments = (clone $this->baseCount('s_competency_assessments', $sid, $scopeRoles, $userScope))
            ->whereIn('status', ['open', 'in_progress'])->count();

        $certifications = (clone $this->baseCount('s_competency_certifications', $sid, $scopeRoles, $userScope))
            ->where('status', 'valid')->count();

        $plans = (clone $this->baseCount('s_competency_development_plans', $sid, $scopeRoles, $userScope))
            ->where('status', 'active')->count();

        return [
            ['key' => 'competencies', 'label' => 'Total Competencies', 'value' => $competencies, 'desc' => 'Published', 'scope' => 'institute'],
            ['key' => 'frameworks', 'label' => 'Active Frameworks', 'value' => $frameworks, 'desc' => 'Active', 'scope' => 'institute'],
            // WAS: roles with a row in the legacy name-keyed s_user_skill_jobrole, out of every role in the library (270+). The gap engine reads
            // jobrole_competency_map, and a library of roles nobody holds says nothing about whether THESE people can be assessed.
            [
                'key' => 'roles_mapped', 'label' => 'Job Roles Mapped', 'value' => $roles['with_requirements'], 'total' => $roles['in_use'],
                'desc' => $roles['in_use'] > 0 ? 'Of ' . $roles['in_use'] . ' roles in use' : 'No roles in use', 'scope' => 'center',
            ],
            ['key' => 'assessments', 'label' => 'Active Assessments', 'value' => $assessments, 'desc' => 'In progress', 'scope' => 'center'],
            ['key' => 'certifications', 'label' => 'Certifications', 'value' => $certifications, 'desc' => 'Valid', 'scope' => 'center'],
            ['key' => 'development_plans', 'label' => 'Development Plans', 'value' => $plans, 'desc' => 'Active', 'scope' => 'center'],
        ];
    }

    /* ----------------------------------------------------------------- *
     * Progress rings
     * ----------------------------------------------------------------- */

    /**
     * `percent` is NULL, not 0, when there is nothing to measure. "0% of assessments completed" and "there are no assessments" are different claims, and the
     * screen printed the first for the second.
     *
     * @param  array{in_use:int, with_requirements:int}  $roles
     */
    private function progress(int $sid, ?array $scopeRoles, array $roles, ?Builder $userScope): array
    {
        $pct = fn (int $part, int $whole): ?int => $whole > 0 ? (int) round(($part / $whole) * 100) : null;

        // Role mapping completion: roles people actually hold that say what the job needs (see summary()).
        $rolePercent = $pct($roles['with_requirements'], $roles['in_use']);

        // Assessment completion: the current employee assessment ledger is
        // competency_assessment_attempt. Keep the cycle table as the fallback
        // for older deployments, so the ring never reports "No data yet"
        // after a submitted assessment merely because the legacy cycle row was
        // not backfilled.
        [$totalAssessments, $completedAssessments] = $this->assessmentCounts($sid, $scopeRoles, $userScope);
        $assessmentPercent = $pct($completedAssessments, $totalAssessments);

        // Certification compliance: valid certifications / all still-relevant
        // (non-revoked) certifications. Count-based so it stays meaningful
        // regardless of how many distinct employee records the tenant holds.
        $validCerts = (clone $this->baseCount('s_competency_certifications', $sid, $scopeRoles, $userScope))
            ->where('status', 'valid')->count();
        $activeCerts = (clone $this->baseCount('s_competency_certifications', $sid, $scopeRoles, $userScope))
            ->where('status', '!=', 'revoked')->count();
        $certPercent = $pct($validCerts, $activeCerts);

        // Development plan completion
        $totalPlans = (clone $this->baseCount('s_competency_development_plans', $sid, $scopeRoles, $userScope))->count();
        $completedPlans = (clone $this->baseCount('s_competency_development_plans', $sid, $scopeRoles, $userScope))
            ->where('status', 'completed')->count();
        $planPercent = $pct($completedPlans, $totalPlans);

        return [
            ['key' => 'role_mapping', 'title' => 'Role Mapping Completion', 'percent' => $rolePercent, 'current' => $roles['with_requirements'], 'total' => $roles['in_use'], 'sub' => 'Roles in use mapped', 'scope' => 'center'],
            ['key' => 'assessment', 'title' => 'Assessment Completion', 'percent' => $assessmentPercent, 'current' => $completedAssessments, 'total' => $totalAssessments, 'sub' => 'Completed Assessments', 'scope' => 'center'],
            ['key' => 'certification', 'title' => 'Certification Compliance', 'percent' => $certPercent, 'current' => $validCerts, 'total' => $activeCerts, 'sub' => 'Valid Certifications', 'scope' => 'center'],
            ['key' => 'development', 'title' => 'Development Plan Completion', 'percent' => $planPercent, 'current' => $completedPlans, 'total' => $totalPlans, 'sub' => 'Completed Plans', 'scope' => 'center'],
        ];
    }

    /** @return array{0:int,1:int} total and completed assessment records */
    private function assessmentCounts(int $sid, ?array $scopeRoles, ?Builder $userScope): array
    {
        if (! $this->tableExists('competency_assessment_attempt')) {
            $legacy = $this->baseCount('s_competency_assessments', $sid, $scopeRoles, $userScope);
            return [(clone $legacy)->count(), (clone $legacy)->where('status', 'completed')->count()];
        }

        $query = DB::table('competency_assessment_attempt as a')
            ->where('a.sub_institute_id', $sid)
            ->whereNotNull('a.submitted_at');
        if ($userScope !== null) {
            $query->whereIn('a.user_id', $userScope);
        }
        if ($scopeRoles !== null) {
            $roleIds = DB::table('s_user_jobrole')->where('sub_institute_id', $sid)->whereNull('deleted_at')
                ->whereIn('jobrole', empty($scopeRoles) ? ['\0__none__'] : $scopeRoles)->pluck('id')->all();
            $query->whereIn('a.user_id', function ($users) use ($sid, $roleIds) {
                $users->from('tbluser')->where('sub_institute_id', $sid)->where(function ($q) use ($roleIds) {
                    $q->whereIn('jobtitle_id', $roleIds ?: [0]);
                    if ($roleIds !== []) {
                        $q->orWhereIn('allocated_standards', array_map('strval', $roleIds));
                    }
                })->select('id');
            });
        }

        $total = (clone $query)->count();
        $completed = (clone $query)->whereIn('a.status', ['submitted', 'completed', 'marked'])->count();
        // Some historical attempts have a submitted timestamp while retaining
        // an in_progress status; submitted_at is the authoritative completion
        // fact for the current assessment flow.
        if ($completed < $total) {
            $completed = (clone $query)->count();
        }

        return [$total, $completed];
    }

    /* ----------------------------------------------------------------- *
     * Work queues
     * ----------------------------------------------------------------- */

    private function workQueues(int $sid, ?int $userId, ?array $scopeRoles, ?Builder $userScope): array
    {
        $today = Carbon::today()->toDateString();
        // QF14: the ONE "expiring soon" window for credentials (90 days, owner's decision, until the organisation sets its own), shared with the register and the other dashboards.
        $expiryDays = CertificationCompliance::expiringDays($sid);
        $expiryWindowEnd = Carbon::today()->addDays($expiryDays)->toDateString();

        // Pending my approvals: dev plans awaiting the current user's approval.
        $myApprovals = 0;
        if ($userId !== null) {
            $myApprovals = (clone $this->baseCount('s_competency_development_plans', $sid, $scopeRoles))
                ->where('approval_status', 'pending_approval')
                ->where('approver_id', $userId)
                ->count();
        }

        $pendingReviews = (clone $this->baseCount('s_competency_assessments', $sid, $scopeRoles, $userScope))
            ->where('review_status', 'pending_review')
            ->count();

        $openAssessments = (clone $this->baseCount('s_competency_assessments', $sid, $scopeRoles, $userScope))
            ->whereIn('status', ['open', 'in_progress'])
            ->count();

        $expiringCerts = (clone $this->baseCount('s_competency_certifications', $sid, $scopeRoles, $userScope))
            ->whereIn('status', ['valid', 'expiring'])
            ->whereNotNull('expiry_date')
            ->whereBetween('expiry_date', [$today, $expiryWindowEnd])
            ->count();

        $overduePlans = (clone $this->baseCount('s_competency_development_plans', $sid, $scopeRoles, $userScope))
            ->where(function ($q) use ($today) {
                $q->where('status', 'overdue')
                    ->orWhere(function ($q2) use ($today) {
                        $q2->whereNotNull('due_date')
                            ->where('due_date', '<', $today)
                            ->whereNotIn('status', ['completed']);
                    });
            })
            ->count();

        /*
         * Capability gaps with no course to close them (X-16). Not scoped
         * through baseCount()/scopeRoles - a request is grained per
         * COMPETENCY, not per job role or per person, so the role-based
         * command-center filters don't apply to it the way they do to the
         * other four queues. Counting `open` only: `course_created`,
         * `dismissed` and `superseded` are resolved states and belong in the
         * inbox's own tabs, not this "needs your attention now" tile.
         */
        /*
         * Guarded by existence, not assumed: this table is new (X-16) and may
         * not have migrated yet on every connection this service can be asked
         * to run against (e.g. a tenant still on an older deploy). A missing
         * table reads as zero, not a broken dashboard.
         */
        $capabilityGaps = $this->tableExists('capability_course_requests')
            ? DB::table('capability_course_requests')
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->where('status', 'open')
                ->count()
            : 0;

        return [
            // `scope`: 'you' = personal, never narrowed; 'center' = follows the Center filter; 'institute' = a request is per competency, not per person.
            ['key' => 'my_approvals', 'label' => 'Pending My Approvals', 'count' => $myApprovals, 'scope' => 'you'],
            ['key' => 'pending_reviews', 'label' => 'Pending Reviews', 'count' => $pendingReviews, 'scope' => 'center'],
            ['key' => 'open_assessments', 'label' => 'Open Assessments', 'count' => $openAssessments, 'scope' => 'center'],
            ['key' => 'expiring_certifications', 'label' => 'Expiring Certifications (' . $expiryDays . ' Days)', 'count' => $expiringCerts, 'scope' => 'center'],
            ['key' => 'overdue_plans', 'label' => 'Overdue Development Plans', 'count' => $overduePlans, 'scope' => 'center'],
            ['key' => 'capability_gaps', 'label' => 'Capability Gaps Needing a Course', 'count' => $capabilityGaps, 'scope' => 'institute'],
        ];
    }

    /* ----------------------------------------------------------------- *
     * Recent activity
     * ----------------------------------------------------------------- */

    private function recentActivity(int $sid, int $limit = 6): array
    {
        $rows = DB::table('s_competency_activity_log')
            ->where('sub_institute_id', $sid)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return $rows->map(function ($row) {
            $timestamp = $row->created_at;

            return [
                'id'        => (int) $row->id,
                'user'      => $row->actor_name ?: 'System',
                'action'    => $row->description ?: $row->action,
                'time'      => $timestamp ? Carbon::parse($timestamp)->diffForHumans() : '',
                'timestamp' => $timestamp,
            ];
        })->all();
    }

    /* ----------------------------------------------------------------- *
     * Assessment calendar
     * ----------------------------------------------------------------- */

    private function assessmentCalendar(int $sid, ?array $scopeRoles, ?Builder $userScope): array
    {
        $today = Carbon::today()->toDateString();
        $in60Days = Carbon::today()->addDays(60)->toDateString();

        // The active cycle, or the next one starting within 60 days.
        $cycle = DB::table('s_competency_assessment_cycles')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($today, $in60Days) {
                $q->where(function ($q2) use ($today) {
                    $q2->where('start_date', '<=', $today)->where('end_date', '>=', $today);
                })->orWhereBetween('start_date', [$today, $in60Days]);
            })
            ->orderBy('start_date')
            ->first();

        $upcomingAssessments = (clone $this->baseCount('s_competency_assessments', $sid, $scopeRoles, $userScope))
            ->whereNotNull('due_date')
            ->whereBetween('due_date', [$today, $in60Days])
            ->count();

        $cyclePayload = null;
        if ($cycle) {
            $start = $cycle->start_date ? Carbon::parse($cycle->start_date) : null;
            $end = $cycle->end_date ? Carbon::parse($cycle->end_date) : null;
            $rangeLabel = $start && $end
                ? $start->format('M j') . ' - ' . $end->format('M j, Y')
                : null;

            $cyclePayload = [
                'id'          => (int) $cycle->id,
                'name'        => $cycle->name,
                'status'      => $cycle->status,
                'start_date'  => $cycle->start_date,
                'end_date'    => $cycle->end_date,
                'range_label' => $rangeLabel,
            ];
        }

        return [
            'cycle'          => $cyclePayload,
            'upcoming_count' => $upcomingAssessments,
        ];
    }

    /* ----------------------------------------------------------------- *
     * Filter options (drives the five dropdowns)
     * ----------------------------------------------------------------- */

    public function filterOptions(int $sid): array
    {
        $roleBase = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        $departments = (clone $roleBase)
            ->whereNotNull('department_id')
            ->where('department_id', '!=', 0)
            ->select('department_id', 'department')
            ->distinct()
            ->orderBy('department')
            ->get()
            ->map(fn ($r) => ['value' => (string) $r->department_id, 'label' => $r->department ?: ('Department ' . $r->department_id)])
            ->unique('value')
            ->values()
            ->all();

        $simpleOptions = function ($column) use ($roleBase) {
            return (clone $roleBase)
                ->whereNotNull($column)
                ->where($column, '!=', '')
                ->select($column)
                ->distinct()
                ->orderBy($column)
                ->pluck($column)
                ->map(fn ($v) => ['value' => (string) $v, 'label' => (string) $v])
                ->all();
        };

        // CENTERS: real places people are assigned to. A new key, separate from `locations` (free text on job roles), exactly as HrDashboardService::filters does.
        $centers = OrgLocations::ready()
            ? DB::table('org_locations')
                ->where('sub_institute_id', $sid)->where('status', 1)->whereNull('deleted_at')
                ->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn ($c) => ['value' => (string) $c->id, 'label' => (string) $c->name])->values()->all()
            : [];

        return [
            'departments'       => $departments,
            'jobroles'          => $simpleOptions('jobrole'),
            'locations'         => $simpleOptions('location'),
            'business_units'    => $simpleOptions('industries'),
            'job_families'      => $simpleOptions('jobrole_category'),
            'centers'           => $centers,
            'centers_available' => $centers !== [],
            'centers_reason'    => $centers !== [] ? null : 'No centers are set up for this organisation yet. Add them under Organization Setup > Centers.',
        ];
    }

    /** information_schema directly - some connections run MariaDB 10.1, where Schema::hasTable() throws. Public for CommandCenterCalendar (one existence rule, not two). */
    public function tableExists(string $table): bool
    {
        return DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        ) !== [];
    }
}
