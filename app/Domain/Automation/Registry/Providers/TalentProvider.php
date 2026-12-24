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
     * The words an application's stage can have (talent_jobapplicationcontroller::STATUSES, and `inactive`, which the stage route still accepts). A test keeps this list equal to the controller's.
     *
     * @var list<string>
     */
    public const STAGES = ['Pending Review', 'Under Review', 'Shortlisted', 'Assessment', 'Interview Scheduled', 'Offered', 'Hired', 'Rejected', 'Completed', 'inactive'];

    /**
     * `performance_goal.changed`, already written by App\Http\Controllers\Api\Performance\PerformanceGoalController when a goal is saved (`action` upsert, with `user_id`,
     * `title` and `status`) or removed (`action` remove, and nothing else about it). Nothing in the Performance back end was changed for this. A saved goal is about the
     * person whose goal it is; a removal names nobody, so the trigger tells the builder to limit the workflow by the goal's status, which a removal never carries.
     *
     * The seven `recruitment.*` moments (finish run of 24 Dec 2026, decision D11) are written by App\Services\Talent\RecruitmentEvents, in the audit row's `with` (`with.<fact>`), and hold ids
     * and plain words only. Their candidate is NOT an employee (an applicant has no account until they accept), so none of them names a person: they are offered to organisation-wide and role
     * workflows only. The ids are `internal`: a step may read them (the offer, the application), nobody types them into a condition or a word.
     */
    public function triggers(): array
    {
        return [
            new TriggerDef('performance_goal.changed', 'A performance goal is saved', 'talent', [
                new FieldDef('status', 'The goal\'s status', 'enum', ['draft', 'active', 'achieved', 'partially_achieved', 'missed', 'cancelled'], 'status'),
                new FieldDef('title', 'The goal', 'string', [], 'title'),
            ], 'user_id', 'A goal in the Performance centre was added or changed. The workflow is about the person whose goal it is. Every save counts, so a goal saved twice starts the workflow twice. A goal that is removed carries no status, so limit the workflow by status to leave removals alone.'),

            new TriggerDef('recruitment.application_stage_changed', 'A candidate moves to another stage', 'talent', [
                new FieldDef('to_stage', 'The stage they moved to', 'enum', self::STAGES, 'with.to_stage'),
                new FieldDef('from_stage', 'The stage they moved from', 'enum', self::STAGES, 'with.from_stage'),
                new FieldDef('application_id', 'The application', 'number', [], 'with.application_id', true),
                new FieldDef('job_id', 'The job posting', 'number', [], 'with.job_id', true),
            ], null, 'A candidate\'s application moved from one stage of the hiring pipeline to another, whoever moved it (HR on the board, or the system when an interview is scheduled or an offer is made). Nothing about the candidate is passed on: no name, address or note. Limit the workflow by the stage it moved to.'),

            new TriggerDef('recruitment.interview_scheduled', 'An interview is scheduled', 'talent', [
                new FieldDef('round_no', 'The round', 'number', [], 'with.round_no'),
                new FieldDef('interview_id', 'The interview', 'number', [], 'with.interview_id', true),
                new FieldDef('application_id', 'The application', 'number', [], 'with.application_id', true),
                new FieldDef('job_id', 'The job posting', 'number', [], 'with.job_id', true),
            ], null, 'An interview was put on the calendar for a candidate. Nothing about the candidate or the panel is passed on.'),

            new TriggerDef('recruitment.interview_cancelled', 'An interview is cancelled', 'talent', [
                new FieldDef('candidate_status', 'The stage the candidate is at now', 'enum', self::STAGES, 'with.candidate_status'),
                new FieldDef('candidate_moved_back', 'The candidate went back to Shortlisted', 'bool', [], 'with.candidate_moved_back'),
                new FieldDef('interview_id', 'The interview', 'number', [], 'with.interview_id', true),
                new FieldDef('application_id', 'The application', 'number', [], 'with.application_id', true),
                new FieldDef('job_id', 'The job posting', 'number', [], 'with.job_id', true),
            ], null, 'HR cancelled an interview that had not started. The reason HR gave is never passed on. The candidate goes back to Shortlisted only when this was their only interview on the calendar.'),

            new TriggerDef('recruitment.offer_sent', 'An offer is sent to a candidate', 'talent', [
                new FieldDef('offer_id', 'The offer', 'number', [], 'with.offer_id', true),
                new FieldDef('application_id', 'The application', 'number', [], 'with.application_id', true),
                new FieldDef('job_id', 'The job posting', 'number', [], 'with.job_id', true),
            ], null, 'An offer reached the candidate: the system mailed it, or HR handed it over with the candidate\'s link. The salary and the letter are never passed on.'),

            new TriggerDef('recruitment.offer_accepted', 'An offer is accepted', 'talent', [
                new FieldDef('channel', 'How it was accepted', 'enum', ['candidate', 'hr'], 'with.channel'),
                new FieldDef('offer_id', 'The offer', 'number', [], 'with.offer_id', true),
                new FieldDef('application_id', 'The application', 'number', [], 'with.application_id', true),
                new FieldDef('job_id', 'The job posting', 'number', [], 'with.job_id', true),
            ], null, 'An offer was accepted, by the candidate on their own link or by HR on their behalf. The person joining is announced separately, when they are added as an employee ("A new person joins").'),

            new TriggerDef('recruitment.offer_declined', 'An offer is declined', 'talent', [
                new FieldDef('channel', 'How it was declined', 'enum', ['candidate', 'hr'], 'with.channel'),
                new FieldDef('offer_id', 'The offer', 'number', [], 'with.offer_id', true),
                new FieldDef('application_id', 'The application', 'number', [], 'with.application_id', true),
                new FieldDef('job_id', 'The job posting', 'number', [], 'with.job_id', true),
            ], null, 'An offer was declined: the candidate said no on their own link, or HR recorded the no (the Reject button on the offer). The reason or note they gave is never passed on.'),

            new TriggerDef('recruitment.requisition_decided', 'A job requisition is decided', 'talent', [
                new FieldDef('decision', 'The decision', 'enum', ['approved', 'rejected'], 'with.decision'),
                new FieldDef('final', 'It was the last step of the approval', 'bool', [], 'with.final'),
                new FieldDef('step', 'The step decided', 'number', [], 'with.step'),
                new FieldDef('of', 'How many steps there are', 'number', [], 'with.of'),
                new FieldDef('job_id', 'The job posting', 'number', [], 'with.job_id', true),
            ], null, 'A step of the approval of a job requisition was decided. A requisition with several steps starts the workflow once per step, so limit it to the last step to hear only the outcome. The remarks of the approver are never passed on.'),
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
