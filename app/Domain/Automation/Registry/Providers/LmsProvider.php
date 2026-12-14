<?php

namespace App\Domain\Automation\Registry\Providers;

use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ActionDef;
use App\Domain\Automation\Registry\ActionRefused;
use App\Domain\Automation\Registry\ActionResult;
use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use App\Domain\Automation\Registry\FieldDef;
use App\Domain\Automation\Registry\ParamDef;
use App\Domain\Automation\Registry\TriggerDef;
use App\Services\Lms\EnrolmentWriter;

/**
 * What Learning can start a workflow from, and the one thing a workflow may do in it.
 *
 *   learning.assignment_due_soon   ScanLearningAssignmentsDue, once per assignment per reminder window. `user_id` is the learner.
 *   assessment.completed           CourseOutcomeService, when an attempt is finished and scored. `user_id` is the learner.
 *
 *   lms.enrol                      Puts people on a course through App\Services\Lms\EnrolmentWriter, "the one place that says this person is on this course":
 *                                  it checks the course and the person belong to the organisation, never makes a second enrolment, and never moves someone who
 *                                  has already finished a course back to "enrolled". That makes the step safe to run twice, which the engine requires.
 *                                  It reaches only the people its `to` names, so it is `targets`: a department head's workflow can use it on the department.
 */
final class LmsProvider implements AutomationModuleProvider
{
    public function module(): string
    {
        return 'lms';
    }

    public function triggers(): array
    {
        return [
            new TriggerDef('learning.assignment_due_soon', 'A course is due soon', 'lms', [
                new FieldDef('course_name', 'The course', 'string', [], 'course_name'),
                new FieldDef('due_date', 'Due on', 'string', [], 'due_date'),
                new FieldDef('days_remaining', 'Days left', 'number', [], 'days_remaining'),
            ], 'user_id', 'A person\'s course reaches one of its due-date reminders. The workflow is about that person.'),

            new TriggerDef('assessment.completed', 'A person finishes an assessment', 'lms', [
                new FieldDef('competency_name', 'The skill assessed', 'string', [], 'competency_name'),
                new FieldDef('percent', 'Their score (percent)', 'number', [], 'percent'),
            ], 'user_id', 'A person\'s assessment attempt is finished and scored. The workflow is about that person.'),
        ];
    }

    public function actions(): array
    {
        return [
            new ActionDef('lms.enrol', 'Put people on a course', 'lms', 'targets', [
                new ParamDef('to', 'Who goes on the course', 'target', true),
                new ParamDef('course_id', 'The course', 'id', true, [], null, null, null, 'Pick the course from the list.', 'lms.course'),
                new ParamDef('due_in_days', 'Finish within (days)', 'number', false, [], 1, 365, null, 'Leave empty for no deadline.'),
            ], fn (ActionContext $c, array $p) => $this->enrol($c, $p), 'Puts each person on the course. Someone who is already on it stays as they are, and nobody who has finished it is moved back.'),
        ];
    }

    /** @param  array<string, mixed>  $p */
    private function enrol(ActionContext $c, array $p): ActionResult
    {
        $people = $c->people((string) $p['to']);
        $courseId = (int) ($p['course_id'] ?? 0);
        $days = (int) ($p['due_in_days'] ?? 0);
        $end = $days >= 1 ? $c->now->addDays(min(365, $days))->format('Y-m-d') : null;

        $writer = new EnrolmentWriter();
        $on = 0;
        foreach ($people as $userId) {
            if ($writer->ensureEnrolment($userId, $courseId, $c->tenantId, 'enrolled', null, $end) !== null) {
                $on++;
            }
        }

        if ($on === 0) {
            throw new ActionRefused('That course does not exist in this organisation, so nobody was put on it.');
        }

        return new ActionResult($on, $on . ' ' . ($on === 1 ? 'person is' : 'people are') . ' on the course.');
    }
}
