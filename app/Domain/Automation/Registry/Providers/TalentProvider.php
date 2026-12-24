<?php

namespace App\Domain\Automation\Registry\Providers;

use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ActionDef;
use App\Domain\Automation\Registry\ActionResult;
use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use App\Domain\Automation\Registry\FieldDef;
use App\Domain\Automation\Registry\RetryableActionException;
use App\Domain\Automation\Registry\TriggerDef;
use App\Services\Talent\OnboardingBusyException;
use App\Services\Talent\OnboardingJourneyFactory;

/**
 * The one thing a workflow may do in Talent: start the onboarding of a person who has just been hired (Stage B, step S2).
 *
 *   talent.start_onboarding   Starts the onboarding journey of the new hire through App\Services\Talent\OnboardingJourneyFactory::fromHire, the SAME code the older
 *                             reactor `onboarding_launcher` (App\Services\Events\OnboardingLauncher) runs when `employee.hired` is delivered, so a journey made by a
 *                             workflow and one made by the reactor are the same journey. It reads the accepted job offer from the event (`offer_id`, an internal fact
 *                             of the `employee.hired` trigger) and is therefore only meaningful in a workflow that starts when a new person joins; anywhere else it
 *                             says so in its result and does nothing.
 *
 *   It is safe to run twice, and safe NEXT TO the reactor: the factory never makes a second journey for one offer, so a workflow and the reactor may both react to the
 *   same hire and exactly one journey exists. The reactor is deliberately NOT removed (see STAGE-B-PLAN.md, S2): removing it would stop onboarding for every organisation
 *   that has not built this workflow.
 *
 *   It changes shared records of the module (a journey, its stages and its tasks), so it is `records`: only a role or whole-organisation workflow may use it. It sends
 *   nothing to anybody; the journey's own tasks are the journey's business, exactly as when the reactor makes it.
 */
final class TalentProvider implements AutomationModuleProvider
{
    public function module(): string
    {
        return 'talent';
    }

    /**
     * `performance_goal.changed`, already written by App\Http\Controllers\Api\Performance\PerformanceGoalController when a goal is saved (`action` upsert, with `user_id`,
     * `title` and `status`) or removed (`action` remove, and nothing else about it). Nothing in the Performance back end was changed for this. A saved goal is about the
     * person whose goal it is; a removal names nobody, so the trigger tells the builder to limit the workflow by the goal's status, which a removal never carries.
     */
    public function triggers(): array
    {
        return [
            new TriggerDef('performance_goal.changed', 'A performance goal is saved', 'talent', [
                new FieldDef('status', 'The goal\'s status', 'enum', ['draft', 'active', 'achieved', 'partially_achieved', 'missed', 'cancelled'], 'status'),
                new FieldDef('title', 'The goal', 'string', [], 'title'),
            ], 'user_id', 'A goal in the Performance centre was added or changed. The workflow is about the person whose goal it is. Every save counts, so a goal saved twice starts the workflow twice. A goal that is removed carries no status, so limit the workflow by status to leave removals alone.'),
        ];
    }

    public function actions(): array
    {
        return [
            new ActionDef('talent.start_onboarding', 'Start onboarding for the new hire', 'talent', 'records', [], fn (ActionContext $c, array $p) => $this->start($c),
                'Starts the onboarding journey of the person who has just joined, from the job offer they accepted. Use it in a workflow that starts when a new person joins. If a journey already exists for that offer, or the person was added directly and not through an offer, nothing new is made, and the history says which.'),
        ];
    }

    private function start(ActionContext $c): ActionResult
    {
        $offerId = (int) ($c->facts['offer_id'] ?? 0);

        // No offer is a result, not a failure (the reactor records it as "skipped" for the same reason): a person added directly in the HR directory has nothing to
        // onboard from. It is answered here, before any table is read.
        if ($offerId <= 0) {
            return $this->noOffer();
        }

        // The department goes through as the hire event carried it, untouched, exactly as the reactor hands it over: the factory decides what counts as a department.
        // Another process is making this very journey (it holds the offer's lock): the engine is told to ask again a little later, which it does without counting a failure.
        try {
            $result = app(OnboardingJourneyFactory::class)->fromHire($c->tenantId, $offerId, $c->facts['department_id'] ?? null);
        } catch (OnboardingBusyException $busy) {
            throw new RetryableActionException($busy->getMessage());
        }

        return match ($result['outcome']) {
            'created' => new ActionResult(1, 'Onboarding was started for the new hire.'),
            'exists' => new ActionResult(0, 'Onboarding had already been started for this hire, so nothing new was made.'),
            'offer_not_found' => new ActionResult(0, 'The job offer for this hire was not found in this organisation, so no onboarding was started.'),
            default => $this->noOffer(),
        };
    }

    private function noOffer(): ActionResult
    {
        return new ActionResult(0, 'This person was not hired through an accepted job offer (or this workflow did not start from a hire), so there is no onboarding to start.');
    }
}
