<?php

namespace App\Domain\Automation\Registry\Providers;

use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use App\Domain\Automation\Registry\FieldDef;
use App\Domain\Automation\Registry\TriggerDef;

/**
 * What HR can start a workflow from. The module has no step of its own yet: what a workflow DOES to people is the core steps (tell, give a task) and the
 * other modules' steps; HR contributes the moments.
 *
 *   employee.hired   Recorded by App\Services\HRMS\EmployeeFactory when a person is added: the entity IS the new employee (`entity_id`), and the payload carries
 *                    `email`, `department_id` and `jobrole_id`. The ids are deliberately NOT offered as conditions: nobody can be asked to type a department's
 *                    number, and the person the workflow is about is always available to the steps as "the person it is about" (their manager, their
 *                    department head, `{{subject_name}}`).
 */
final class HrmsProvider implements AutomationModuleProvider
{
    public function module(): string
    {
        return 'hrms';
    }

    public function triggers(): array
    {
        return [
            new TriggerDef('employee.hired', 'A new person joins', 'hrms', [
                new FieldDef('email', 'Their e-mail address', 'string', [], 'email'),
            ], 'entity_id', 'Someone was added to the organisation as a new employee. The workflow is about that person.'),
        ];
    }

    public function actions(): array
    {
        return [];
    }
}
