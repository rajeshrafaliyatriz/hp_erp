<?php

namespace App\Domain\Onboarding\Engine;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\PeopleProof;
use App\Domain\Onboarding\Proof\ProofContext;
use App\Domain\Onboarding\Proof\ProofResult;
use App\Domain\Onboarding\State\StateStore;
use App\Domain\Onboarding\Viewer;
use App\Domain\Onboarding\Visibility\RightsGate;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

/**
 * THE PEOPLE VIEW: every real person of one organisation and how far each has got (management only; the caller has already shown the right to ask).
 *
 * WHO. `tbluser` of the organisation with `status = 1`, not soft-deleted, group delegates left out: the same people `Proof::people()` counts (`PeopleProof::query`).
 * Fifty to a page, ordered by name then id. No other organisation's person can appear: the first condition of the one query that lists them is the organisation.
 *
 * HOW EACH PERSON IS READ. The step list a person sees depends on their profile (the rights on each step's screen) and their role, not on who they are, so the gate and the
 * role are worked out ONCE PER DISTINCT PROFILE on the page. The organisation's steps are the same for everybody, so each organisation proof is read once for the whole
 * page. A person's own steps are read for the whole page at once: a proof that can batch (`BatchProof`: rows with a user column, an event by the viewer) answers with ONE
 * GROUP BY query for all fifty; one that cannot is asked a person at a time.
 *
 * WHAT THE MANAGER SEES. The numbers are the LISTED person's own view (the steps THEY can see). Whether the manager could open those screens does not change them: this
 * is the management view, and it is gated by its own right (`/platform-services/onboarding`), not by the manager's rights on every module. (Recorded as a decision in the
 * report; the alternative, limiting each person to what the manager can also see, would make "3 of 8" differ from what the person reads.)
 *
 * QUERY BUDGET (per page, whatever the number of people on it, up to 50):
 *     2   the page: the count and the fifty people
 *     1   their profiles (role keys)
 *     1   the menu rows of every gate link
 *   <=3   rights per distinct profile P on the page (one per right in use: view, add, edit)        => at most 3P
 *     1   the state rows of the organisation and of the fifty
 *     O   one per organisation step any of them can see (each proof's own queries)
 *     U   one per batchable personal step any of them can see; one per PERSON for a personal step that cannot batch (none do today)
 * It does not grow with the number of people: the tests count the queries for 5 and for 50 people and require the same number.
 */
final class PeopleReport
{
    public const PER_PAGE = 50;

    public function __construct(private readonly CatalogueRegistry $catalogue, private readonly StateStore $state)
    {
    }

    /** @return array{people: list<array<string,mixed>>, page: int, pages: int, total: int} */
    public function run(int $tenant, ?string $module, int $page): array
    {
        $page = max(1, $page);
        $total = (int) PeopleProof::query($tenant)->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));

        $users = PeopleProof::query($tenant)
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->forPage($page, self::PER_PAGE)
            ->get(['id', 'first_name', 'last_name', 'user_name', 'user_profile_id']);

        if ($users->isEmpty()) {
            return ['people' => [], 'page' => $page, 'pages' => $pages, 'total' => $total];
        }

        $inScope = $module === null ? array_values($this->catalogue->steps()) : ($this->catalogue->journey($module)?->steps ?? []);
        $needed = $this->withPrerequisites($inScope);

        // Role and gate, once per distinct profile.
        $roles = $this->rolesOf($users->pluck('user_profile_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all());
        $gate = new RightsGate($tenant, $this->catalogue->gateLinks());
        $granted = [];
        foreach ($roles as $profileId => $roleKey) {
            $granted[$profileId] = $roleKey === null ? [] : $gate->granted($profileId, array_values($needed));
        }

        $userIds = $users->pluck('id')->map(fn ($id) => (int) $id)->all();
        $rows = $this->state->load($tenant, [0, ...$userIds]);

        // Who may see which personal step, so each is read once for everybody who can.
        $audience = [];   // step key => list of user ids
        foreach ($users as $user) {
            $profileId = (int) $user->user_profile_id;

            if (($roles[$profileId] ?? null) === null) {
                continue;
            }

            foreach ($needed as $step) {
                if ($step->scope === 'user' && $step->isDerived() && isset($granted[$profileId][$step->key]) && $step->isForRole($roles[$profileId])) {
                    $audience[$step->key][] = (int) $user->id;
                }
            }
        }

        $personal = [];   // step key => user id => result
        foreach ($audience as $key => $ids) {
            $personal[$key] = SafeProof::runMany($this->catalogue->step($key)->proof, $tenant, $ids);
        }

        $orgMemo = [];
        $orgProof = function (Step $step) use (&$orgMemo, $tenant): ProofResult {
            return $orgMemo[$step->key] ??= SafeProof::run($step->proof, new ProofContext($tenant));
        };

        $people = [];
        foreach ($users as $user) {
            $id = (int) $user->id;
            $profileId = (int) $user->user_profile_id;
            $roleKey = $roles[$profileId] ?? null;

            $name = trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name));
            $person = ['id' => $id, 'name' => $name !== '' ? $name : (string) $user->user_name, 'roleLabel' => Viewer::labelFor($roleKey), 'done' => 0, 'total' => 0, 'next' => null];

            if ($roleKey !== null) {
                $evaluator = new StepEvaluator(
                    $this->catalogue, $roleKey, $granted[$profileId] ?? [], $rows[0] ?? [], $rows[$id] ?? [],
                    $orgProof,
                    fn (Step $step): ProofResult => $personal[$step->key][$id] ?? new ProofResult(false),
                );

                foreach ($inScope as $step) {
                    if (! $evaluator->isVisible($step)) {
                        continue;
                    }

                    $status = $evaluator->status($step);

                    if ($status->status === StepStatus::SKIPPED) {
                        continue;
                    }

                    $person['total']++;
                    $person['done'] += $status->status === StepStatus::DONE ? 1 : 0;
                    $person['next'] ??= $status->status === StepStatus::TODO ? $step->title : null;
                }
            }

            $people[] = $person;
        }

        return ['people' => $people, 'page' => $page, 'pages' => $pages, 'total' => $total];
    }

    /**
     * The steps in scope and every step they come after (any journey), because a step waits on a prerequisite that may live elsewhere.
     *
     * @param  list<Step>  $steps
     * @return array<string, Step>
     */
    private function withPrerequisites(array $steps): array
    {
        $all = [];
        $queue = $steps;

        while ($queue !== []) {
            $step = array_pop($queue);

            if (isset($all[$step->key])) {
                continue;
            }

            $all[$step->key] = $step;

            foreach ($step->after as $key) {
                if (($prerequisite = $this->catalogue->step($key)) !== null) {
                    $queue[] = $prerequisite;
                }
            }
        }

        return $all;
    }

    /**
     * profile id => role key (null when it cannot be resolved), from ONE query, by the same rule as everywhere else (`RoleKey::fromProfile`).
     *
     * @param  list<int>  $profileIds
     * @return array<int, ?string>
     */
    private function rolesOf(array $profileIds): array
    {
        $roles = array_fill_keys($profileIds, null);

        if ($profileIds === []) {
            return $roles;
        }

        foreach (DB::table('tbluserprofilemaster')->whereIn('id', $profileIds)->get(['id', 'role_key', 'name']) as $profile) {
            $roles[(int) $profile->id] = RoleKey::fromProfile($profile);
        }

        return $roles;
    }
}
