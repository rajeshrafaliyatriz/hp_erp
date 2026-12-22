<?php

namespace App\Domain\Onboarding\Engine;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\ProofResult;
use App\Domain\Onboarding\State\StateStore;
use Closure;

/**
 * THE STATE TABLE OF CONTRACT.md SECTION 4, FOR ONE PERSON. The Viewer path and the People path both build one of these, so the two cannot drift.
 *
 * What it is given (it reads no database itself): which steps passed the rights gate, the person's role, the manual state rows (the organisation's and the person's own),
 * and two ways to ask a proof (`orgProof` for an organisation step, `userProof` for a person's own). What it decides:
 *
 *   visible   the gate passed AND the person's role is in the step's audience. Nothing is evaluated, named or counted for a step that is not visible.
 *   status    derived step: the data proves it (done), else a skip that is still allowed (skipped), else todo. Manual step: an acknowledgement (done), else a skip, else todo.
 *             Data wins over a stale skip. A todo step with an unfinished prerequisite the person can see is `waiting`; a prerequisite they cannot see is ignored, because
 *             naming it would reveal it, and a skipped prerequisite releases the step.
 *
 * Statuses are worked out lazily and remembered, so a prerequisite in another journey is evaluated only when something waits on it.
 */
final class StepEvaluator
{
    /** @var array<string, StepStatus> */
    private array $memo = [];

    /**
     * @param  array<string, true>  $granted  step key => the gate passed
     * @param  array<string, object>  $orgState  step key => state row of the organisation (user id 0)
     * @param  array<string, object>  $myState  step key => state row of this person
     * @param  Closure(Step): ProofResult  $orgProof
     * @param  Closure(Step): ProofResult  $userProof
     */
    public function __construct(
        private readonly CatalogueRegistry $catalogue,
        private readonly ?string $roleKey,
        private readonly array $granted,
        private readonly array $orgState,
        private readonly array $myState,
        private readonly Closure $orgProof,
        private readonly Closure $userProof,
    ) {
    }

    public function isVisible(Step $step): bool
    {
        return isset($this->granted[$step->key]) && $step->isForRole($this->roleKey);
    }

    /** @return list<Step> the steps of a journey this person may see, in the order the catalogue gives them */
    public function visibleSteps(Journey $journey): array
    {
        return array_values(array_filter($journey->steps, fn (Step $step) => $this->isVisible($step)));
    }

    /** The step must be visible: asking about one that is not is a caller's mistake, and the answer is never built from a step the person may not see. */
    public function status(Step $step): StepStatus
    {
        if (isset($this->memo[$step->key])) {
            return $this->memo[$step->key];
        }

        $state = ($step->scope === 'org' ? $this->orgState : $this->myState)[$step->key] ?? null;
        $skipped = $state !== null && $state->status === StateStore::SKIPPED && $step->skippable;

        if ($step->isDerived()) {
            $proof = ($step->scope === 'org' ? $this->orgProof : $this->userProof)($step);

            if ($proof->done) {
                return $this->memo[$step->key] = new StepStatus(StepStatus::DONE, $proof->detail, $proof->have, $proof->need);
            }
            if ($skipped) {
                return $this->memo[$step->key] = new StepStatus(StepStatus::SKIPPED, $proof->detail, $proof->have, $proof->need, null, $state);
            }

            return $this->memo[$step->key] = $this->openOrWaiting($step, $proof);
        }

        if ($state !== null && $state->status === StateStore::ACKNOWLEDGED) {
            return $this->memo[$step->key] = new StepStatus(StepStatus::DONE, null, null, null, null, $state);
        }
        if ($skipped) {
            return $this->memo[$step->key] = new StepStatus(StepStatus::SKIPPED, null, null, null, null, $state);
        }

        return $this->memo[$step->key] = $this->openOrWaiting($step, new ProofResult(false));
    }

    private function openOrWaiting(Step $step, ProofResult $proof): StepStatus
    {
        foreach ($step->after as $key) {
            $prerequisite = $this->catalogue->step($key);

            if ($prerequisite === null || ! $this->isVisible($prerequisite)) {
                continue;
            }

            if (! $this->status($prerequisite)->isFinished()) {
                return new StepStatus(StepStatus::WAITING, null, $proof->have, $proof->need, $prerequisite);
            }
        }

        return new StepStatus(StepStatus::TODO, $proof->detail, $proof->have, $proof->need);
    }
}
