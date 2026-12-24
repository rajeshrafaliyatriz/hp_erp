<?php

namespace App\Domain\Automation\Registry\Providers;

use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use App\Domain\Automation\Registry\FieldDef;
use App\Domain\Automation\Registry\TriggerDef;

/**
 * What the Process builder (App\Domain\Process) lets a workflow react to. A process is people-work over days, a list of steps each done by a named person; a
 * workflow is automation. The border (docs/platform-services/process-builder/REQUEST-TO-WORKFLOWS-SESSION.md) is that a workflow can LISTEN to a process, here, and
 * start one (the "Start a process" action, not built: it needs a process picker on the builder and the Process builder's own `startFromAutomation()` wrapper).
 *
 * Both moments are written by App\Domain\Process\Engine\ProcessRunEngine, through the event recorder, with these facts in the payload (read from `withFacts()`):
 * `process_id`, `process_name`, `run_id`, `run_name`, and for a step `step_title`.
 *
 *   process.run.completed   Every step of a run is done. About the RUN, not about one person, so it has no subject: only role and whole-organisation workflows may
 *                           listen for it (the same rule as a skill gap).
 *   process.step.attention  A step cannot go on (nobody can do it) and the process owner has to act. Once per step and reason. The payload's `reason` is a machine code
 *                           (`assignee_not_active`, `task_deleted`, `needs_outcome`, `no_school_year`), which a person could not type into a condition or read in a notice,
 *                           so it is deliberately NOT offered as a fact; the step's title and the process's name are.
 *
 * The module is `task`: a process run is a set of tasks in Task Management, and the module's rights already decide who may see a workflow of it.
 */
final class ProcessProvider implements AutomationModuleProvider
{
    public function module(): string
    {
        return 'task';
    }

    public function triggers(): array
    {
        return [
            new TriggerDef('process.run.completed', 'A process is finished', 'task', [
                new FieldDef('process_name', 'The process', 'string', [], 'process_name'),
                new FieldDef('run_name', 'This run of it', 'string', [], 'run_name'),
            ], null, 'Every step of a run of a process is done. The workflow is about that run, not about one person.'),
            new TriggerDef('process.step.attention', 'A process step needs attention', 'task', [
                new FieldDef('process_name', 'The process', 'string', [], 'process_name'),
                new FieldDef('run_name', 'This run of it', 'string', [], 'run_name'),
                new FieldDef('step_title', 'The step', 'string', [], 'step_title'),
            ], null, 'A step of a run cannot go on and the process owner has to act. The workflow is about that run, not about one person.'),
        ];
    }

    public function actions(): array
    {
        return [];
    }
}
