<?php

namespace App\Services\Competency;

use App\Support\Competency\UsableCompetencies;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * THE ORGANISATION'S OWN JOB ROLES, AND WHAT EACH ONE CAN BE ASSESSED ON - ONE QUERY FOR EVERY SCREEN THAT LISTS THEM (Talent round 2, 25 Dec 2026).
 *
 * Two screens pick a job role to write an exam for: the Competency module's "New assessment" (AiAssessmentController::jobroles) and Recruitment > Candidate assessments > "New exam template"
 * (TalentAssessmentController::jobroles). The second one used to read the GLOBAL catalogue `s_jobrole` (3,347 roles, no organisation column) while everything it saved was checked
 * against the organisation's own library `s_user_jobrole`, so a role it offered was refused ("not in your organisation's library") or, worse, landed in the wrong id space. Both now ask HERE,
 * so the two lists, and the number each shows beside a role, cannot drift apart again.
 *
 * What a role "has" is counted exactly the way the generators count it (FO11, UsableCompetencies): a competency that is archived (and, with the approval gate on, not approved) does not count.
 *
 *   withCompetencyCounts   every live role of the organisation with the number of usable competencies mapped to it (jobrole_competency_map rows). A role with none is still listed.
 *   usableItems            the KASBA items a paper for ONE role can cite (the very rows AssessmentGenerator::scopedItems builds a paper from).
 *   kasbaCoverage          for many roles in one grouped query: usable competencies that HAVE items, and the items. This, not the bare map count, decides whether a competency paper can be written.
 *
 * Reads only. Uses where / whereIn / group by / count, valid on the live MariaDB 10.1.
 */
final class TenantJobRoles
{
    /**
     * @param  list<int>|null  $onlyIds  narrow to these role ids (null = the whole library)
     * @return Collection<int, object{id:int|string, name:?string, department:?string, competency_count:int|string}>
     */
    public static function withCompetencyCounts(int $tenant, ?string $search = null, ?array $onlyIds = null): Collection
    {
        // FO11: a role whose only requirements are archived (or, with the approval gate ON, not approved) has nothing to assess; the count follows the generator.
        $hidden = UsableCompetencies::hiddenIds($tenant);
        $term = trim((string) $search);

        return DB::table('s_user_jobrole as j')
            ->leftJoin('jobrole_competency_map as m', function ($join) use ($tenant, $hidden) {
                $join->on('m.jobrole_id', '=', 'j.id')->where('m.sub_institute_id', '=', $tenant);
                if ($hidden !== []) {
                    $join->whereNotIn('m.competency_id', $hidden);
                }
            })
            ->where('j.sub_institute_id', $tenant)
            ->whereNull('j.deleted_at')
            ->when($onlyIds !== null, fn ($q) => $q->whereIn('j.id', array_map('intval', $onlyIds)))
            ->when($term !== '', function ($q) use ($term) {
                $like = '%' . addcslashes($term, '%_\\') . '%';
                $q->where(fn ($w) => $w->where('j.jobrole', 'like', $like)->orWhere('j.department', 'like', $like));
            })
            ->groupBy('j.id', 'j.jobrole', 'j.department')
            ->orderBy('j.jobrole')
            ->get([
                'j.id',
                'j.jobrole as name',
                'j.department',
                DB::raw('COUNT(m.id) as competency_count'),
            ]);
    }

    /**
     * The KASBA items a paper for this role can cite: the items of the competencies the role requires, archived ones left out. Each row carries what the paper's citation freezes
     * (competency and required level) and what the roll-up weighs (item weight, mandatory).
     *
     * @return Collection<int, object>
     */
    public static function usableItems(int $tenant, int $jobroleId): Collection
    {
        return UsableCompetencies::scope(
            DB::table('jobrole_competency_map as m')
                ->join('competency_kasba_item as k', 'k.competency_id', '=', 'm.competency_id')
                ->leftJoin('competency as c', 'c.id', '=', 'm.competency_id')
                ->where('m.sub_institute_id', $tenant)->where('k.sub_institute_id', $tenant)
                ->where('m.jobrole_id', $jobroleId)
                ->orderBy('c.name')->orderBy('k.id'),
            $tenant,
            'm.competency_id'
        )->get([
            'k.id', 'k.kasba_type', 'k.item_label', 'k.competency_id', 'k.weight',
            'c.name as competency_name', 'm.required_proficiency', 'm.is_mandatory',
        ]);
    }

    /**
     * For each role: how many usable competencies have at least one KASBA item, and how many items that is. A role absent from the answer has none. One grouped query, not one per role.
     *
     * @param  list<int>|null  $roleIds  null = every role of the organisation (no long IN list)
     * @return array<int, array{competencies:int, items:int}>
     */
    public static function kasbaCoverage(int $tenant, ?array $roleIds = null): array
    {
        if ($roleIds !== null && $roleIds === []) {
            return [];
        }

        $rows = UsableCompetencies::scope(
            DB::table('jobrole_competency_map as m')
                ->join('competency_kasba_item as k', function ($join) {
                    $join->on('k.competency_id', '=', 'm.competency_id')->on('k.sub_institute_id', '=', 'm.sub_institute_id');
                })
                ->where('m.sub_institute_id', $tenant)
                ->when($roleIds !== null, fn ($q) => $q->whereIn('m.jobrole_id', array_map('intval', $roleIds)))
                ->groupBy('m.jobrole_id'),
            $tenant,
            'm.competency_id'
        )->selectRaw('m.jobrole_id as jobrole_id, COUNT(DISTINCT m.competency_id) as competencies, COUNT(DISTINCT k.id) as items')->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->jobrole_id] = ['competencies' => (int) $row->competencies, 'items' => (int) $row->items];
        }

        return $out;
    }
}
