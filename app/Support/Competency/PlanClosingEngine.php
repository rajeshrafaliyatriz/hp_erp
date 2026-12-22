<?php

namespace App\Support\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Services\Competency\EngineEvidence;
use App\Services\Competency\EngineRules;
use App\Services\Competency\EngineSwitches;
use App\Services\Competency\ProficiencyService;
use Illuminate\Support\Facades\DB;

/**
 * WHAT THE ONE CAPABILITY ENGINE SAYS FOR A PLAN'S COMPETENCY AND A PLAN'S PERSON (PL2b, 7 Dec 2026). The only place the close step and the preview ask the engine.
 *
 * It asks in the order a person would:
 *
 *   1. Is the number the plan holds a COMPETENCY of this organisation? A plan's `competency_id` is one of two kinds of number that share a range (CompetencyNames: tenant 1's 160 seeded
 *      plans hold skill-era ids; measuring "competency 155" for one of them would read a DIFFERENT competency's ratings). An id that is not a competency is `unmeasured` with a reason,
 *      never a verdict about somebody else's competency.
 *   2. Does the plan's role require that competency? Then the answer is the gap trait's own row (ResolvesCompetencyGap::competencyGapFor - the very rows the plan's Gaps tab shows), so
 *      the plan screen and the close step cannot disagree. A bar of 0 / NULL on that row is "no bar" and falls through to 3.
 *   3. Otherwise (the role does not require it, or the role is not known): the bar is the level the plan itself recorded when it was made (`target_level`, PL1), and the person's level is
 *      the same roll-up (ProficiencyService) and the same evidence (EngineEvidence) the trait reads, classified by the same rule (EngineRules through PlanClosing::state). No bar at all
 *      is `no_target`.
 *
 * Read only: SELECT statements and nothing else. Never throws for a missing optional piece (no role, no target, no ratings); each is a state with a sentence.
 *
 * Measured on dev / live 7 Dec 2026 (the same 165 plans on both): of the 45 completed plans that name a competency, 44 name one their role does not require and 1 has no resolvable role,
 * so step 3 - not the role's row - is the answer for almost every plan that exists today.
 */
final class PlanClosingEngine
{
    use ResolvesCompetencyGap;

    /** @var array<string, array> gap answers already read in this request, keyed tenant:person:role (the preview asks about many plans of the same people) */
    private array $gaps = [];

    /**
     * @param  object  $plan  a row of s_competency_development_plans (user_id, competency_id, jobrole_id, jobrole, created_at, and target_level when the column exists)
     * @return array{state: string, level: float|null, required: int|null, name: string|null, reason: string|null, newest_rated_at: string|null, source: string, competency_id: int, user_id: int}
     */
    public function verdict(object $plan, int $sid): array
    {
        $competencyId = (int) ($plan->competency_id ?? 0);
        $userId = (int) ($plan->user_id ?? 0);

        $verdict = [
            'state'           => EngineRules::UNMEASURED,
            'level'           => null,
            'required'        => null,
            'name'            => null,
            'reason'          => null,
            'newest_rated_at' => null,
            'source'          => 'none',
            'competency_id'   => $competencyId,
            'user_id'         => $userId,
        ];

        $looked = CompetencyNames::lookupMany($sid, [0 => ['id' => $competencyId, 'saved_at' => $plan->created_at ?? null]])[0] ?? [];
        $verdict['name'] = $looked['name'] ?? null;

        if ($userId <= 0) {
            return ['reason' => 'no_person'] + $verdict;
        }
        if (($looked['source'] ?? null) !== CompetencyNames::FROM_COMPETENCY) {
            return ['reason' => 'not_a_competency'] + $verdict;
        }
        // FO11 (7 Dec): an ARCHIVED competency (or, with the approval gate on, one that is not approved) no longer counts anywhere in the gap, so a plan on it must not close as "met" on
        // ratings that no longer count. Only a manager's written reason can close it.
        if (\App\Support\Competency\UsableCompetencies::hiddenIds($sid, [$competencyId]) !== []) {
            return ['reason' => 'not_counted'] + $verdict;
        }

        $switches = app(EngineSwitches::class)->for($sid);

        // 2. the role's own row: the same one the plan's Gaps tab shows
        $row = $this->roleRow($plan, $sid, $userId, $competencyId);
        if ($row !== null && (int) $row['required_proficiency'] > 0) {
            return [
                'state'           => (string) $row['state'],
                'level'           => $row['measured_level'] === null ? null : (float) $row['measured_level'],
                'required'        => (int) $row['required_proficiency'],
                'newest_rated_at' => $row['newest_rated_at'] ?? null,
                'source'          => 'role',
            ] + $verdict;
        }

        // 3. the plan's own bar, read through the same roll-up, evidence and rule
        $target = (int) ($plan->target_level ?? 0);
        $required = $target > 0 ? $target : null;
        $level = app(ProficiencyService::class)->rollUp($sid, $userId, [$competencyId])[$competencyId]['level'] ?? null;
        $level = $level === null ? null : (float) $level;

        $selfOnly = false;
        $newest = null;
        if ($level !== null && (! empty($switches[EngineSwitches::SELF_RATING]) || (int) ($switches[EngineSwitches::STALE_DAYS] ?? 0) > 0)) {
            $fact = app(EngineEvidence::class)->load($sid, [$userId], [$competencyId])[$userId][$competencyId] ?? null;
            $selfOnly = (bool) ($fact['self_only'] ?? false);
            $newest = $fact['newest'] ?? null;
        }

        return [
            'state'           => PlanClosing::state($required, $level, $selfOnly, $newest, $switches, EngineRules::today()),
            'level'           => $level,
            'required'        => $required,
            'newest_rated_at' => $newest,
            'source'          => $required !== null ? 'plan' : 'none',
        ] + $verdict;
    }

    /**
     * Counts for the preview: how many of the organisation's completed plans that name a competency the engine would NOT have let close today, by state. Looks at no more than $limit
     * plans (oldest id first) and says how many it looked at, so a very large organisation cannot make the preview slow.
     *
     * @return array{completed_plans: int, completed_with_competency: int, checked: int, by_state: array<string, int>, would_not_close: int, can_not_be_checked: int}
     */
    public function previewForTenant(int $sid, int $limit = 200): array
    {
        $base = DB::table('s_competency_development_plans')->where('sub_institute_id', $sid)->whereNull('deleted_at')->where('status', PlanClosing::STATUS_CLOSED);
        $completed = (clone $base)->count();
        $withCompetency = (clone $base)->whereNotNull('competency_id')->where('competency_id', '<>', 0);
        $total = (clone $withCompetency)->count();

        $byState = [];
        $checked = 0;
        $unmeasurable = 0;
        foreach ($withCompetency->orderBy('id')->limit($limit)->get() as $plan) {
            $verdict = $this->verdict($plan, $sid);
            $byState[$verdict['state']] = ($byState[$verdict['state']] ?? 0) + 1;
            // an older skill's number, or a plan with no person: the engine cannot re-measure these at all
            $unmeasurable += in_array($verdict['reason'], ['no_person', 'not_a_competency', 'not_counted'], true) ? 1 : 0;
            $checked++;
        }
        ksort($byState);

        return [
            'completed_plans'           => $completed,
            'completed_with_competency' => $total,
            'checked'                   => $checked,
            'by_state'                  => $byState,
            'would_not_close'           => $checked - ($byState[EngineRules::MET] ?? 0),
            'can_not_be_checked'        => $unmeasurable,
        ];
    }

    /** The gap trait's row for this competency in the plan's role, or null (no role resolved, or the role does not require it). */
    private function roleRow(object $plan, int $sid, int $userId, int $competencyId): ?array
    {
        $roleId = ! empty($plan->jobrole_id) ? (int) $plan->jobrole_id : $this->resolveJobroleIdByName($sid, $plan->jobrole ?? null);
        if (! $roleId) {
            return null;
        }

        $key = $sid . ':' . $userId . ':' . $roleId;
        $this->gaps[$key] ??= $this->competencyGapFor($sid, $userId, $roleId);

        foreach ($this->gaps[$key]['competencies'] as $row) {
            if ((int) $row['competency_id'] === $competencyId) {
                return $row;
            }
        }

        return null;
    }
}
