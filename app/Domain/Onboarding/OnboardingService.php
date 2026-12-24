<?php

namespace App\Domain\Onboarding;

use App\Domain\Audit\Audit;
use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Engine\PeopleReport;
use App\Domain\Onboarding\Engine\SafeProof;
use App\Domain\Onboarding\Engine\StepEvaluator;
use App\Domain\Onboarding\Engine\StepStatus;
use App\Domain\Onboarding\Errors\OnboardingForbidden;
use App\Domain\Onboarding\Errors\OnboardingInvalid;
use App\Domain\Onboarding\Errors\OnboardingNotFound;
use App\Domain\Onboarding\Proof\ProofContext;
use App\Domain\Onboarding\Proof\ProofResult;
use App\Domain\Onboarding\State\StateStore;
use App\Domain\Onboarding\Visibility\ManageRight;
use App\Domain\Onboarding\Visibility\RightsGate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ONBOARDING: WHICH STEPS A PERSON MAY SEE, WHICH ARE DONE, WHAT THEY CAN DO ABOUT THEM (CONTRACT.md sections 2 to 6).
 *
 * Nothing here remembers progress. Every call reads the catalogue, the person's rights and the organisation's real rows, and answers. The only thing stored is what data
 * cannot prove (a skip, an acknowledgement, "journey seen"), in `g2g_onboarding_state`.
 *
 * THE SAFETY PROPERTY: a step that is not visible to the person (its screen is off or not theirs, they hold no right on it, their role is not its audience) is never
 * evaluated, counted, named or acted on. An unknown key and a hidden key answer the same way (not found), so asking cannot reveal that a hidden step exists.
 *
 * Identity is a `Viewer` the controller built from the token. This class takes nothing from the request.
 */
final class OnboardingService
{
    public function __construct(private readonly ?CatalogueRegistry $catalogue = null, private readonly ?StateStore $state = null)
    {
    }

    /**
     * The journeys this person may see, each with its progress and next step; `$module` narrows it to one (a module they cannot see, or nobody defines, simply gives
     * none).
     *
     * @return array{viewer: array<string,mixed>, journeys: list<array<string,mixed>>}
     */
    public function overview(Viewer $viewer, ?string $module = null): array
    {
        $out = ['viewer' => $this->viewerBlock($viewer), 'journeys' => []];

        if (! $viewer->hasRole()) {
            return $out;
        }

        $context = $this->context($viewer);

        foreach ($this->catalogue()->journeys() as $journey) {
            if ($module !== null && $module !== '' && $journey->module !== $module) {
                continue;
            }

            $steps = $context['evaluator']->visibleSteps($journey);

            if ($steps === []) {
                continue;
            }

            $out['journeys'][] = $this->card($journey, $steps, $context);
        }

        return $out;
    }

    /** One journey's steps for this person. Not found when they may see none of them. */
    public function journey(Viewer $viewer, string $module): array
    {
        $journey = $this->catalogue()->journey($module);

        if ($journey === null || ! $viewer->hasRole()) {
            throw new OnboardingNotFound();
        }

        $context = $this->context($viewer);
        $steps = $context['evaluator']->visibleSteps($journey);

        if ($steps === []) {
            throw new OnboardingNotFound();
        }

        $statuses = array_map(fn (Step $step) => $context['evaluator']->status($step), $steps);
        $actors = $this->actorNames($viewer->tenant, $statuses);

        return [
            'module' => $journey->module,
            'title' => $journey->title,
            'blurb' => $journey->blurb,
            'steps' => array_map(fn (Step $step, StepStatus $status) => $this->present($step, $status, $actors), $steps, $statuses),
        ];
    }

    /**
     * The state of SOME steps for this person, in one pass: what `journey()` says for each, without evaluating the journeys they sit in. For a caller (the dashboard checklist)
     * that wants a handful of steps spread over several journeys and would otherwise pay for a whole visibility context per journey.
     *
     *   - ONE visibility context for the whole call: one query for the menu rows, one for the organisation's switched-on rows (the sidebar chain), at most three for the rights
     *     (view, add, edit), one for the state rows, and one for the names of the people behind a manual state. None of it grows with the number of keys asked.
     *   - Proofs are read ONLY for the steps asked for and for the prerequisites (`after`) they need to be judged waiting or to do (the evaluator is lazy and remembers).
     *   - A key the person may not see, and a key nobody defines, are simply absent: nothing about them is read, evaluated or named, and the two cannot be told apart.
     *
     * Each entry is exactly the array `journey()` presents for that step (status, detail, progress, action, waitingOn, canSkip, ...), in the order the keys were given.
     *
     * @param  list<string>  $stepKeys
     * @return array<string, array<string, mixed>>  step key => the step as the screen reads it
     */
    public function statusesFor(Viewer $viewer, array $stepKeys): array
    {
        if (! $viewer->hasRole()) {
            return [];
        }

        $catalogue = $this->catalogue();
        $wanted = [];

        foreach ($stepKeys as $key) {
            if (is_string($key) && ($step = $catalogue->step($key)) !== null) {
                $wanted[$key] = $step;
            }
        }

        if ($wanted === []) {
            return [];
        }

        $evaluator = $this->context($viewer)['evaluator'];
        $visible = array_filter($wanted, fn (Step $step) => $evaluator->isVisible($step));

        if ($visible === []) {
            return [];
        }

        $statuses = array_map(fn (Step $step) => $evaluator->status($step), $visible);
        $actors = $this->actorNames($viewer->tenant, array_values($statuses));

        $out = [];
        foreach ($visible as $key => $step) {
            $out[$key] = $this->present($step, $statuses[$key], $actors);
        }

        return $out;
    }

    /**
     * skip, acknowledge or reopen one step. Returns the step as the screen shows it after the change.
     *
     * Not found: the key is not in the catalogue, or the step is not visible to this person (the same answer for both).
     * Invalid (422): a derived step cannot be acknowledged (data proves it, nobody ticks it); only a skippable step can be skipped; a step that is already done, or that
     * is waiting on another, cannot be acknowledged or skipped out of order. Saying the same thing twice is not an error: skipping a skipped step or reopening one with no
     * state changes nothing, writes no second audit row and answers with the step.
     */
    public function setState(Viewer $viewer, string $key, string $action, ?string $note = null): array
    {
        $step = $this->catalogue()->step($key);

        if ($step === null || ! $viewer->hasRole()) {
            throw new OnboardingNotFound();
        }

        $context = $this->context($viewer);
        $evaluator = $context['evaluator'];

        if (! $evaluator->isVisible($step)) {
            throw new OnboardingNotFound();
        }

        if (! in_array($action, ['skip', 'acknowledge', 'reopen'], true)) {
            throw new OnboardingInvalid('That is not something a step can be asked to do.');
        }

        $note = $note === null ? null : trim($note);
        $note = $note === '' ? null : $note;

        if ($note !== null && mb_strlen($note) > 255) {
            throw new OnboardingInvalid('The note is too long. Keep it under 255 characters.');
        }

        $owner = $step->scope === 'org' ? 0 : $viewer->userId;
        $before = $evaluator->status($step);

        match ($action) {
            'skip' => $this->skip($viewer, $step, $owner, $before, $note),
            'acknowledge' => $this->acknowledge($viewer, $step, $owner, $before),
            'reopen' => $this->reopen($viewer, $step, $owner),
        };

        // The step as it reads now: a new evaluation from the stored state, so the answer is what the next request would say.
        $fresh = $this->context($viewer);
        $status = $fresh['evaluator']->status($step);

        return $this->present($step, $status, $this->actorNames($viewer->tenant, [$status]));
    }

    /**
     * Mark journeys as opened by this person. Only a journey the person can see is written (a name they may not see is ignored, and a name nobody defines too, with the same
     * answer), and the answer lists only journeys that are now seen.
     *
     * @param  list<string>  $modules
     * @return array{modules: list<string>}
     */
    public function markSeen(Viewer $viewer, array $modules): array
    {
        if (! $viewer->hasRole()) {
            return ['modules' => []];
        }

        $wanted = array_values(array_unique(array_filter(array_map('strval', $modules), fn (string $module) => in_array($module, CatalogueRegistry::MODULES, true))));

        if ($wanted === []) {
            return ['modules' => []];
        }

        $context = $this->context($viewer);
        $seen = [];

        foreach ($this->catalogue()->journeys() as $journey) {
            if (in_array($journey->module, $wanted, true) && $context['evaluator']->visibleSteps($journey) !== []) {
                $seen[] = $journey->module;
            }
        }

        $this->store()->markSeen($viewer->tenant, $viewer->userId, $seen);

        return ['modules' => $seen];
    }

    /**
     * Everyone in the organisation and how far each has got (management only). `module` limits the steps counted to one journey.
     *
     * @return array{people: list<array<string,mixed>>, page: int, pages: int, total: int}
     */
    public function people(Viewer $viewer, ?string $module = null, int $page = 1): array
    {
        if (! $viewer->hasRole() || ! ManageRight::held($viewer)) {
            throw new OnboardingForbidden();
        }

        if ($module !== null && $module !== '' && $this->catalogue()->journey($module) === null) {
            throw new OnboardingNotFound();
        }

        return (new PeopleReport($this->catalogue(), $this->store()))->run($viewer->tenant, $module === '' ? null : $module, $page);
    }

    // ─── building blocks ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function catalogue(): CatalogueRegistry
    {
        return $this->catalogue ?? CatalogueRegistry::current();
    }

    private function store(): StateStore
    {
        return $this->state ?? new StateStore();
    }

    /** @return array{role: ?string, roleLabel: ?string, canManage: bool, notice: ?string} */
    private function viewerBlock(Viewer $viewer): array
    {
        return [
            'role' => $viewer->roleKey,
            'roleLabel' => $viewer->roleLabel(),
            'canManage' => $viewer->hasRole() && ManageRight::held($viewer),
            'notice' => $viewer->hasRole() ? null : 'no_role',
        ];
    }

    /**
     * Everything one request needs about one person: the gate result, the state rows and the evaluator that turns them into statuses.
     *
     * @return array{evaluator: StepEvaluator, mine: array<string, object>}
     */
    private function context(Viewer $viewer): array
    {
        $catalogue = $this->catalogue();
        $gate = new RightsGate($viewer->tenant, $catalogue->gateLinks());
        $granted = $gate->granted((int) $viewer->profileId, array_values($catalogue->steps()));

        $rows = $this->store()->load($viewer->tenant, [0, $viewer->userId]);
        $proofContext = new ProofContext($viewer->tenant, $viewer->userId);

        // An organisation step does not depend on who asks: a proof is read at most once per request, however many steps wait on it.
        $memo = [];
        $ask = function (Step $step) use (&$memo, $proofContext): ProofResult {
            return $memo[$step->key] ??= SafeProof::run($step->proof, $proofContext);
        };

        return [
            'evaluator' => new StepEvaluator($catalogue, $viewer->roleKey, $granted, $rows[0] ?? [], $rows[$viewer->userId] ?? [], $ask, $ask),
            'mine' => $rows[$viewer->userId] ?? [],
        ];
    }

    /**
     * One journey's card for the overview.
     *
     * `setup` counts the organisation's steps (the progress everyone shares) and `mine` the person's own, each over the steps they can see, with skipped steps taken out of
     * the total and reported on their own. `next` is the first step still to do, in the order the catalogue gives; one that is waiting is not offered.
     *
     * @param  list<Step>  $steps
     * @param  array{evaluator: StepEvaluator, mine: array<string, object>}  $context
     */
    private function card(Journey $journey, array $steps, array $context): array
    {
        $counts = ['org' => ['done' => 0, 'total' => 0, 'skipped' => 0], 'user' => ['done' => 0, 'total' => 0, 'skipped' => 0]];
        $next = null;

        foreach ($steps as $step) {
            $status = $context['evaluator']->status($step);
            $group = &$counts[$step->scope];

            if ($status->status === StepStatus::SKIPPED) {
                $group['skipped']++;
            } else {
                $group['total']++;
                $group['done'] += $status->status === StepStatus::DONE ? 1 : 0;
            }
            unset($group);

            if ($next === null && $status->status === StepStatus::TODO) {
                $next = ['key' => $step->key, 'title' => $step->title, 'scope' => $step->scope];
            }
        }

        return [
            'module' => $journey->module,
            'title' => $journey->title,
            'blurb' => $journey->blurb,
            'isNew' => ! isset($context['mine'][StateStore::journeyKey($journey->module)]),
            'setup' => $counts['org'],
            'mine' => $counts['user'],
            'next' => $next,
        ];
    }

    /**
     * One step as the screen reads it (CONTRACT.md section 6).
     *
     * @param  array<int, string>  $actors  user id => name
     */
    private function present(Step $step, StepStatus $status, array $actors): array
    {
        $open = in_array($status->status, [StepStatus::TODO, StepStatus::WAITING], true);

        return [
            'key' => $step->key,
            'kind' => $step->kind,
            'scope' => $step->scope,
            'title' => $step->title,
            'why' => $step->why,
            'doneWhen' => $step->doneWhen,
            'status' => $status->status,
            'detail' => $status->detail,
            'progress' => $status->have === null && $status->need === null ? null : ['have' => $status->have, 'need' => $status->need],
            'action' => ['label' => $step->actionLabel, 'link' => $step->actionLink],
            'waitingOn' => $status->waitingOn === null ? null : ['key' => $status->waitingOn->key, 'title' => $status->waitingOn->title],
            'canSkip' => $step->skippable && $open,
            'canAcknowledge' => ! $step->isDerived() && ($status->status === StepStatus::TODO || $status->status === StepStatus::SKIPPED),
            'state' => $status->state === null ? null : [
                'status' => (string) $status->state->status,
                'by' => $actors[(int) $status->state->actor_id] ?? null,
                'at' => Carbon::parse($status->state->updated_at, config('app.timezone'))->utc()->format('Y-m-d\TH:i:s\Z'),
                'note' => $status->state->note,
            ],
        ];
    }

    /**
     * The names of the people who made the states in force, in ONE query and only inside the organisation.
     *
     * @param  list<StepStatus>  $statuses
     * @return array<int, string>
     */
    private function actorNames(int $tenant, array $statuses): array
    {
        $ids = [];
        foreach ($statuses as $status) {
            if ($status->state !== null) {
                $ids[(int) $status->state->actor_id] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        $names = [];
        foreach (DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', array_keys($ids))->get(['id', 'first_name', 'last_name', 'user_name']) as $user) {
            $name = trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name));
            $names[(int) $user->id] = $name !== '' ? $name : (string) $user->user_name;
        }

        return $names;
    }

    // ─── the three manual actions ──────────────────────────────────────────────────────────────────────────────────────────────────────

    private function skip(Viewer $viewer, Step $step, int $owner, StepStatus $before, ?string $note): void
    {
        if (! $step->skippable) {
            throw new OnboardingInvalid('This step cannot be skipped.');
        }
        if ($before->status === StepStatus::SKIPPED) {
            return;
        }
        if ($before->status === StepStatus::DONE) {
            throw new OnboardingInvalid('This step is already done.');
        }

        $this->write($viewer, $step, $owner, StateStore::SKIPPED, $note, 'getting_started.step_skipped');
    }

    private function acknowledge(Viewer $viewer, Step $step, int $owner, StepStatus $before): void
    {
        if ($step->isDerived()) {
            throw new OnboardingInvalid('This step is ticked off when the work is done, not by hand.');
        }
        if ($before->status === StepStatus::DONE) {
            return;
        }
        if ($before->status === StepStatus::WAITING) {
            throw new OnboardingInvalid('Finish "' . ($before->waitingOn?->title ?? 'the step before it') . '" first.');
        }

        $this->write($viewer, $step, $owner, StateStore::ACKNOWLEDGED, null, 'getting_started.step_acknowledged');
    }

    private function reopen(Viewer $viewer, Step $step, int $owner): void
    {
        DB::transaction(function () use ($viewer, $step, $owner) {
            $removed = $this->store()->remove($viewer->tenant, $owner, $step->key);

            if ($removed === null) {
                return;
            }

            Audit::event('getting_started.step_reopened')
                ->tenant($viewer->tenant)->actor($viewer->userId)
                ->subject('onboarding_step', null, $step->title)
                ->with(['step' => $step->key, 'title' => $step->title, 'was' => (string) $removed->status, 'scope' => $step->scope])
                ->idempotency('getting_started.step_reopened:' . $removed->id . ':' . $removed->created_at)
                ->write();
        });
    }

    private function write(Viewer $viewer, Step $step, int $owner, string $status, ?string $note, string $audit): void
    {
        DB::transaction(function () use ($viewer, $step, $owner, $status, $note, $audit) {
            $row = $this->store()->put($viewer->tenant, $owner, $step->key, $status, $note, $viewer->userId);

            Audit::event($audit)
                ->tenant($viewer->tenant)->actor($viewer->userId)
                ->subject('onboarding_step', null, $step->title)
                ->with(array_filter(['step' => $step->key, 'title' => $step->title, 'scope' => $step->scope, 'note' => $note], fn ($value) => $value !== null))
                // One real action = one row incarnation: the id and the moment that row was CREATED (it does not change when the row is updated, and survives an id being
                // handed out again after a restart on the older MariaDB).
                ->idempotency($audit . ':' . $row->id . ':' . $row->created_at)
                ->write();
        });
    }
}
