<?php

namespace App\Support\Competency;

use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Services\Competency\RoleFitScores;
use App\Services\Dashboard\WorkforceMetricsService;
use Illuminate\Support\Facades\DB;

/**
 * WHAT THE GROUP WEIGHTS WOULD CHANGE, BEFORE ANYONE TURNS THE SWITCH ON (FO8, 7 Dec 2026). Read only: every statement is a SELECT and nothing here ever writes a weight or the switch.
 *
 * It takes the people the Dashboard counts (the organisation's active people, WorkforceMetricsService::activeEmployeeQuery), the job role each one holds (the first of their two role columns
 * that names a role of this organisation), that role's requirements (the join RoleFit makes) - and asks RoleFitScores for each person's fit WITH the weights as they are saved now. RoleFitScores
 * is the very code the ranking runs, and it hands back both numbers for a person: the plain mean (`fit_score_unweighted`, what the fit is today) and the weighted one (`fit_score`). So the
 * preview cannot promise a figure the ranking will not give: it IS the ranking, asked about every person's own role.
 *
 * It answers, for the people who have a fit at all: how many would see a different number, by how many percentage points on average, and the largest change. It works whether or not the
 * switch is on (it is about what turning it on does), and with no weights typed it shows what equal weights do.
 */
final class GroupWeightPreview
{
    use ResolvesEmployeeJobRole;

    /** A change smaller than this (a fit is a fraction; 0.00005 = a twentieth of a percentage point) is rounding, not a change. */
    private const EPSILON = 0.00005;

    public function __construct(private readonly WorkforceMetricsService $workforce, private readonly RoleFitScores $scores)
    {
    }

    /**
     * @param  int  $limit  how many people to measure (the first by id); `limited` says when the organisation has more
     * @return array<string, mixed>
     */
    public function forTenant(int $tenant, int $limit = 300): array
    {
        $overview = GroupWeightStore::overview($tenant);
        $base = [
            'available'     => $overview['available'],
            'switch_on'     => GroupWeightStore::switchOn($tenant),
            'groups'        => count($overview['groups']),
            'people_in_scope' => 0,
            'people_checked'  => 0,
            'roles_checked'   => 0,
            'people_with_fit' => 0,
            'people_changed'  => 0,
            'average_points'  => 0.0,
            'largest_points'  => 0.0,
            'limited'         => false,
            'limit'           => $limit,
        ];
        if (! $overview['available']) {
            return $base;
        }

        $query = $this->workforce->activeEmployeeQuery($tenant)->orderBy('tbluser.id');
        $inScope = (int) (clone $query)->count();
        $users = $query->limit($limit)->get(['tbluser.id', 'tbluser.first_name', 'tbluser.last_name', 'tbluser.jobtitle_id', 'tbluser.allocated_standards']);

        $candidates = [];
        foreach ($users as $user) {
            $candidates[(int) $user->id] = $this->candidateJobRoleIds($user);
        }
        $existingRoles = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->whereIn('id', collect($candidates)->flatten()->unique()->values()->all() ?: [0])
            ->pluck('id')->map(fn ($id) => (int) $id)->flip();

        $byRole = [];
        foreach ($users as $user) {
            foreach ($candidates[(int) $user->id] as $candidate) {
                if (isset($existingRoles[$candidate])) {
                    $byRole[$candidate][] = $user;
                    break;
                }
            }
        }

        $deltas = [];
        $withFit = 0;
        $checked = 0;
        $roles = 0;

        foreach ($byRole as $roleId => $people) {
            // FO11: the same requirements Role fit uses, so the preview reads the numbers the ranking will show (an archived competency, or an unapproved one with the gate ON, is not in them)
            $required = UsableCompetencies::scope(
                DB::table('jobrole_competency_map as m')
                    ->join('competency as c', 'c.id', '=', 'm.competency_id')
                    ->where('m.sub_institute_id', $tenant)
                    ->where('m.jobrole_id', $roleId),
                $tenant,
                'm.competency_id'
            )->get(['m.competency_id', 'm.required_proficiency', 'c.name', 'c.code']);
            if ($required->isEmpty()) {
                continue;
            }
            $roles++;
            $checked += count($people);

            $weighting = GroupWeightStore::weightingFor($tenant, $required->pluck('competency_id')->all(), $overview, true);
            if ($weighting === null || ! $weighting['applied']) {
                continue;
            }

            foreach ($this->scores->score($tenant, $required, collect($people), $weighting)['rows'] as $row) {
                if ($row['fit_score_unweighted'] === null && $row['fit_score'] === null) {
                    continue;
                }
                $withFit++;
                $delta = abs((float) ($row['fit_score'] ?? 0.0) - (float) ($row['fit_score_unweighted'] ?? 0.0));
                if ($delta > self::EPSILON) {
                    $deltas[] = $delta * 100.0;
                }
            }
        }

        return [
            'people_in_scope' => $inScope,
            'people_checked'  => $checked,
            'roles_checked'   => $roles,
            'people_with_fit' => $withFit,
            'people_changed'  => count($deltas),
            'average_points'  => $deltas === [] ? 0.0 : round(array_sum($deltas) / count($deltas), 1),
            'largest_points'  => $deltas === [] ? 0.0 : round(max($deltas), 1),
            'limited'         => $inScope > $limit,
        ] + $base;
    }
}
