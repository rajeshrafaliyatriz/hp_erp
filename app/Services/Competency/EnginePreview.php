<?php

namespace App\Services\Competency;

use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Services\Dashboard\WorkforceMetricsService;
use App\Support\Competency\UsableCompetencies;
use App\Support\Competency\UsableRatings;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * WHAT THE THREE ENGINE SWITCHES WOULD CHANGE, BEFORE ANYONE TURNS ONE ON (FO1a-c, 5 Dec 2026). Read only: every statement is a SELECT, and nothing here ever writes a switch.
 *
 * It takes the same population the Dashboard counts - the organisation's active people (WorkforceMetricsService::activeEmployeeQuery), the job role each one holds (the first of their
 * two role columns that names a role of this organisation), that role's requirements (the join competencyGapFor makes) and the levels ProficiencyService::rollUpMany returns - adds the
 * two facts the switches need (EngineEvidence) and classifies every (person, requirement) row FIVE ways with EngineRules, the one place the states are decided:
 *
 *   today                        every switch off: what the engine says now
 *   no_target_is_not_met         only that switch on
 *   self_rating_is_unverified    only that switch on
 *   stale_after_days             only that switch on, at the window asked for
 *   all                          all three on
 *
 * Because the classification IS the engine's, a preview cannot promise something the switch will not do. For each scenario it reports the six counts (met, gap, unmeasured, no_target,
 * unverified, stale), how many rows / people / competencies differ from today's answer, and the Dashboard's own people figures (CapabilityCoverage::summarise: in scope, with a role,
 * assessable, measured, with a gap, meeting every requirement) so "people meeting every requirement" can be read before -> after.
 *
 * `today` in a scenario is the engine's answer (a missing target counts as 0, so it can read met); the Dashboard has always shown "no target" separately, so its figures do not move
 * for the no-target switch - the engine's rows do.
 */
final class EnginePreview
{
    use ResolvesEmployeeJobRole;

    /** key => owner-facing name. The keys are the array keys of `scenarios`. */
    public const SCENARIOS = [
        'today' => 'Today (every switch off)',
        EngineSwitches::NO_TARGET => 'A requirement with no target is not met',
        EngineSwitches::SELF_RATING => 'A rating people give themselves is unverified',
        EngineSwitches::STALE_DAYS => 'A rating older than the window is stale',
        'all' => 'All three on',
    ];

    public const STATES = [
        EngineRules::MET, EngineRules::GAP, EngineRules::UNMEASURED, EngineRules::NO_TARGET, EngineRules::UNVERIFIED, EngineRules::STALE,
    ];

    public function __construct(
        private readonly WorkforceMetricsService $workforce,
        private readonly ProficiencyService $proficiency,
        private readonly EngineEvidence $evidence,
        private readonly EngineSwitches $switches,
    ) {
    }

    /**
     * @param  int  $staleDays  the window the stale scenarios use (the owner's number is 180)
     * @return array<string, mixed>
     */
    public function forTenant(int $tenant, int $staleDays = 180, ?string $today = null): array
    {
        $today ??= EngineRules::today();

        [$users, $people, $requirementsByRole, $levels, $facts] = $this->load($tenant);

        $rows = [];
        foreach ($people as $person) {
            if ($person['role_id'] === null) {
                continue;
            }
            foreach ($requirementsByRole[$person['role_id']] ?? [] as $req) {
                $uid = $person['id'];
                $cid = (int) $req['competency_id'];
                $fact = $facts[$uid][$cid] ?? null;
                $level = $levels[$uid][$cid] ?? null;
                $rows[] = [
                    'user_id' => $uid,
                    'competency_id' => $cid,
                    'required' => $req['required'],
                    'level' => $level,
                    'self_only' => $level !== null && (bool) ($fact['self_only'] ?? false),
                    'newest' => $fact['newest'] ?? null,
                ];
            }
        }

        $out = [
            'tenant' => $tenant,
            'today' => $today,
            'stale_days' => $staleDays,
            'current' => $this->switches->for($tenant),
            'facts' => $this->facts($tenant, $staleDays, $today, count($users), $people, $rows),
            'scenarios' => [],
        ];

        $off = EngineRules::off();
        foreach ($this->switchSets($staleDays) as $key => $set) {
            $counts = array_fill_keys(self::STATES, 0);
            $changedRows = 0;
            $changedPeople = [];
            $changedCompetencies = [];

            foreach ($rows as $row) {
                $state = EngineRules::classify($row['required'], $row['level'], $row['self_only'], $row['newest'], $set, $today);
                $counts[$state]++;

                if ($state !== EngineRules::classify($row['required'], $row['level'], $row['self_only'], $row['newest'], $off, $today)) {
                    $changedRows++;
                    $changedPeople[$row['user_id']] = true;
                    $changedCompetencies[$row['competency_id']] = true;
                }
            }

            $out['scenarios'][$key] = [
                'label' => self::SCENARIOS[$key],
                'switches' => $set,
                'counts' => $counts,
                'changed' => ['rows' => $changedRows, 'people' => count($changedPeople), 'competencies' => count($changedCompetencies)],
                'dashboard' => CapabilityCoverage::summarise($people, $requirementsByRole, $levels, [], [], 1, $facts, $set, $today)['people'],
            ];
        }

        return $out;
    }

    /** @return array<string, array<string, bool|int>> */
    private function switchSets(int $staleDays): array
    {
        return [
            'today' => EngineRules::off(),
            EngineSwitches::NO_TARGET => EngineSwitches::normalise([EngineSwitches::NO_TARGET => true]),
            EngineSwitches::SELF_RATING => EngineSwitches::normalise([EngineSwitches::SELF_RATING => true]),
            EngineSwitches::STALE_DAYS => EngineSwitches::normalise([EngineSwitches::STALE_DAYS => $staleDays]),
            'all' => EngineSwitches::normalise([EngineSwitches::NO_TARGET => true, EngineSwitches::SELF_RATING => true, EngineSwitches::STALE_DAYS => $staleDays]),
        ];
    }

    /**
     * People, their roles, the roles' requirements, the levels and the evidence - read the way CommandCenterService::capabilityHealth reads them.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: list<array{id:int, center_id:?int, role_id:?int}>, 2: array<int, list<array<string,mixed>>>, 3: array<int, array<int, ?float>>, 4: array}
     */
    private function load(int $tenant): array
    {
        $users = $this->workforce->activeEmployeeQuery($tenant)->get(['tbluser.id', 'tbluser.jobtitle_id', 'tbluser.allocated_standards']);

        $candidates = [];
        foreach ($users as $user) {
            $candidates[(int) $user->id] = $this->candidateJobRoleIds($user);
        }
        $existingRoles = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->whereIn('id', collect($candidates)->flatten()->unique()->values()->all() ?: [0])
            ->pluck('id')->map(fn ($id) => (int) $id)->flip();

        $people = [];
        foreach ($users as $user) {
            $roleId = null;
            foreach ($candidates[(int) $user->id] as $candidate) {
                if (isset($existingRoles[$candidate])) {
                    $roleId = $candidate;
                    break;
                }
            }
            $people[] = ['id' => (int) $user->id, 'center_id' => null, 'role_id' => $roleId];
        }

        $roleIds = array_values(array_unique(array_filter(array_column($people, 'role_id'))));
        $requirementsByRole = [];
        $competencyIds = [];
        if ($roleIds !== []) {
            // The same join as ResolvesCompetencyGap::competencyGapFor, so a requirement is the same requirement here and on every screen.
            // FO11: the same requirements the engine counts, so the numbers beside the switches are the numbers the switches would change (an archived competency, or an unapproved one with
            // the gate ON, is not in them). Nothing hidden = the query exactly as it was.
            $reqs = UsableCompetencies::scope(
                DB::table('jobrole_competency_map as m')
                    ->join('competency as c', 'c.id', '=', 'm.competency_id')
                    ->where('m.sub_institute_id', $tenant)
                    ->whereIn('m.jobrole_id', $roleIds),
                $tenant,
                'm.competency_id'
            )->get(['m.jobrole_id', 'm.competency_id', 'm.required_proficiency', 'm.is_mandatory', 'c.name']);
            foreach ($reqs as $r) {
                $requirementsByRole[(int) $r->jobrole_id][] = [
                    'competency_id' => (int) $r->competency_id,
                    'name' => (string) $r->name,
                    'required' => $r->required_proficiency !== null ? (int) $r->required_proficiency : null,
                    'mandatory' => (bool) $r->is_mandatory,
                ];
                $competencyIds[(int) $r->competency_id] = true;
            }
        }
        $competencyIds = array_keys($competencyIds);

        $assessable = array_values(array_unique(array_map(
            fn ($p) => $p['id'],
            array_filter($people, fn ($p) => $p['role_id'] !== null && isset($requirementsByRole[$p['role_id']]))
        )));

        $levels = [];
        $facts = [];
        if ($competencyIds !== [] && $assessable !== []) {
            foreach ($this->proficiency->rollUpMany($tenant, $assessable, $competencyIds) as $uid => $perCompetency) {
                foreach ($perCompetency as $cid => $figures) {
                    $levels[(int) $uid][(int) $cid] = $figures['level'];
                }
            }
            $facts = $this->evidence->load($tenant, $assessable, $competencyIds);
        }

        return [$users, $people, $requirementsByRole, $levels, $facts];
    }

    /**
     * The numbers that do not depend on any switch.
     *
     * @param  list<array{id:int, center_id:?int, role_id:?int}>  $people
     * @param  list<array<string,mixed>>  $rows
     * @return array<string, mixed>
     */
    private function facts(int $tenant, int $staleDays, string $today, int $activePeople, array $people, array $rows): array
    {
        $definitions = UsableCompetencies::scope(DB::table('jobrole_competency_map')->where('sub_institute_id', $tenant), $tenant, 'competency_id')
            ->selectRaw('COUNT(*) as n, SUM(CASE WHEN required_proficiency IS NULL OR required_proficiency = 0 THEN 1 ELSE 0 END) as no_target')
            ->first();

        // X1: the preview counts what the engine counts, so a rating marked as test data is not counted here either.
        $ratings = UsableRatings::scope(DB::table('competency_kasba_rating'))
            ->where('sub_institute_id', $tenant)
            ->selectRaw('COUNT(*) as n, MIN(rated_at) as oldest, MAX(rated_at) as newest')
            ->first();

        $cutoff = (new DateTimeImmutable($today))->modify("-{$staleDays} days")->format('Y-m-d');
        $older = UsableRatings::scope(DB::table('competency_kasba_rating'))->where('sub_institute_id', $tenant)->where('rated_at', '<', $cutoff . ' 00:00:00')->count();

        $measured = array_filter($rows, fn ($r) => $r['level'] !== null);

        return [
            'people_active' => $activePeople,
            'people_with_role' => count(array_filter($people, fn ($p) => $p['role_id'] !== null)),
            'requirement_definitions' => (int) ($definitions->n ?? 0),
            'requirement_definitions_without_target' => (int) ($definitions->no_target ?? 0),
            'requirement_rows' => count($rows),
            'requirement_rows_without_target' => count(array_filter($rows, fn ($r) => $r['required'] === null || $r['required'] <= 0)),
            'measured_pairs' => count($measured),
            'self_only_pairs' => count(array_filter($measured, fn ($r) => $r['self_only'])),
            'ratings_total' => (int) ($ratings->n ?? 0),
            'ratings_older_than_stale_days' => $older,
            'oldest_rating' => $ratings->oldest ?? null,
            'newest_rating' => $ratings->newest ?? null,
        ];
    }
}
