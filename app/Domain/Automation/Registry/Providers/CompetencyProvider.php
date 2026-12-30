<?php

namespace App\Domain\Automation\Registry\Providers;

use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use App\Domain\Automation\Registry\FieldDef;
use App\Domain\Automation\Registry\TriggerDef;

/**
 * What Capability Intelligence can start a workflow from. Every payload below was read from the code that records the event, not from a description of it:
 *
 *   capability.course_gap_flagged  CapabilityGapResponder found a skill gap that no mapped course can close. It is about a REQUEST that affects `affected_count`
 *                                  people, not about one person, so it has no subject: only role and whole-organisation workflows may listen for it.
 *   certification.expiring         ScanCertificationExpiry, once per certification per renewal window. `user_id` is the holder.
 *   development_plan.overdue       ScanOverduePlans (`competency:scan-overdue-plans`, every morning), once per plan and due date, with the payload PlanOverdue::payload writes. `user_id` is
 *                                  the plan's person. The three facts below are read from that payload by the same names (a test pins them to the emitter). The trigger itself has no
 *                                  window: what keeps a first run from announcing months of backlog is the sweep's own `--within-days=30`, which routes/console.php passes, so a workflow
 *                                  listening here hears the plans that fell due in the last 30 days and nothing older.
 *
 * The competency engine already reacts to a gap by itself (it assigns a mapped course, or flags HR). A workflow here ADDS to that (a task, a notice to someone
 * the engine does not tell, such as a manager); it never replaces it, and it never writes a rating. The same holds for an overdue plan: the inbox notice to the person (and, while the
 * plan waits for approval, to the approver) is the dispatcher's and stays as it is; a workflow adds the manager and HR.
 */
final class CompetencyProvider implements AutomationModuleProvider
{
    public function module(): string
    {
        return 'competency';
    }

    public function triggers(): array
    {
        return [
            new TriggerDef('capability.course_gap_flagged', 'A skill gap has no course to close it', 'competency', [
                new FieldDef('competency_name', 'The skill', 'string', [], 'competency_name'),
                new FieldDef('required_proficiency', 'The level that is needed', 'number', [], 'required_proficiency'),
                new FieldDef('affected_count', 'How many people need it', 'number', [], 'affected_count'),
            ], null, 'People are missing a skill and no course is linked to it yet. This is about a group of people, not one person.'),

            new TriggerDef('certification.expiring', 'A certification is about to expire', 'competency', [
                new FieldDef('certification_name', 'The certification', 'string', [], 'certification_name'),
                new FieldDef('expiry_date', 'Expires on', 'string', [], 'expiry_date'),
                new FieldDef('days_remaining', 'Days left', 'number', [], 'days_remaining'),
            ], 'user_id', 'A person\'s certification reaches one of its renewal reminders. The workflow is about that person.'),

            new TriggerDef('development_plan.overdue', 'A development plan is overdue', 'competency', [
                new FieldDef('plan_title', 'The plan', 'string', [], 'plan_title'),
                new FieldDef('due_date_label', 'Was due on', 'string', [], 'due_date_label'),
                new FieldDef('days_overdue', 'Days overdue', 'number', [], 'days_overdue'),
            ], 'user_id', 'A person\'s development plan is past its due date and is not finished. It is announced once for each plan and due date, and only for plans that fell due in the last 30 days. The workflow is about that person.'),
        ];
    }

    public function actions(): array
    {
        return [];
    }
}
