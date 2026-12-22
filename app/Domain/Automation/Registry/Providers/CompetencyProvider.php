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
 *
 * The competency engine already reacts to a gap by itself (it assigns a mapped course, or flags HR). A workflow here ADDS to that (a task, a notice to someone
 * the engine does not tell, such as a manager); it never replaces it, and it never writes a rating.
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
        ];
    }

    public function actions(): array
    {
        return [];
    }
}
