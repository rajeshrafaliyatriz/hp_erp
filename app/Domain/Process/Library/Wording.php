<?php

namespace App\Domain\Process\Library;

/**
 * The plain-English words for who does a step and what kind of step it is (Docs/platform-services/process-builder/CONTRACT.md section 1, decision M14). The screens show
 * these as they come: "step", "who", "nobody yet", never a technical word.
 */
final class Wording
{
    /** What a person reads for each kind of step. `human` steps raise a task for somebody; `automatic` ones complete as soon as they are reached. */
    public const STEP_TYPES = [
        'task' => ['label' => 'Task', 'human' => true],
        'approval' => ['label' => 'Approval', 'human' => true],
        'decision' => ['label' => 'Decision', 'human' => true],
        'milestone' => ['label' => 'Milestone', 'human' => true],
        'wait_delay' => ['label' => 'Wait', 'human' => false],
        'notification' => ['label' => 'Notify', 'human' => false],
        'sop_reference' => ['label' => 'SOP reference', 'human' => false],
        'policy_reference' => ['label' => 'Policy reference', 'human' => false],
        'rule_reference' => ['label' => 'Rule reference', 'human' => false],
        'start' => ['label' => 'Start', 'human' => false],
        'end' => ['label' => 'End', 'human' => false],
        'sub_process' => ['label' => 'Sub-process', 'human' => true],
    ];

    /** The steps a first-time user is offered when adding one. Start and End are fixed; a sub-process stays readable but is not offered. */
    public const OFFERED = ['task', 'approval', 'decision', 'milestone', 'wait_delay', 'notification', 'sop_reference', 'policy_reference', 'rule_reference'];

    /** The ways to say who does a step: `needs` is what the step must also carry (a person, a role, the name of a field). */
    public const ASSIGNEE_TYPES = [
        'specific_user' => ['label' => 'A named person', 'needs' => 'user', 'department_only' => false],
        'role' => ['label' => 'Anyone with a role', 'needs' => 'role', 'department_only' => false],
        'department_head' => ['label' => 'The head of the department', 'needs' => null, 'department_only' => true],
        'run_starter' => ['label' => 'The person who starts the process', 'needs' => null, 'department_only' => false],
        'previous_doer' => ['label' => 'The person who did the step before', 'needs' => null, 'department_only' => false],
        'subject_manager' => ['label' => 'The manager of the person it is about', 'needs' => null, 'department_only' => false],
        'dynamic_field' => ['label' => 'A person named when it starts', 'needs' => 'field', 'department_only' => false],
    ];

    private const ROLE_LABELS = [
        'employee' => 'Employee', 'reporting_manager' => 'Reporting manager', 'department_head' => 'Department head', 'hr_executive' => 'HR executive',
        'hr_manager' => 'HR manager', 'administrator' => 'Administrator', 'executive' => 'Executive', 'auditor' => 'Auditor', 'recruiter' => 'Recruiter',
    ];

    public static function roleLabel(string $roleKey): string
    {
        return self::ROLE_LABELS[$roleKey] ?? ucfirst(str_replace('_', ' ', $roleKey));
    }

    public static function stepLabel(string $type): string
    {
        return self::STEP_TYPES[$type]['label'] ?? ucfirst(str_replace('_', ' ', $type));
    }

    public static function isHuman(string $type): bool
    {
        return self::STEP_TYPES[$type]['human'] ?? false;
    }

    /**
     * Who does this step, in words. A step that needs a person and has none says "Nobody yet": a state that is visible, and that Publish will not accept.
     *
     * @param  array<int, string>  $names  user id => name
     */
    public static function assignee(string $stepType, ?string $type, ?string $value, array $names): ?string
    {
        // A Notify step names the person it tells, so it is worded like the steps a person does; Start, End, a Wait and a Reference have nobody to name.
        if (! self::isHuman($stepType) && $stepType !== 'notification') {
            return null;
        }

        return match ($type) {
            'specific_user' => ctype_digit((string) $value) ? ($names[(int) $value] ?? 'Somebody who is no longer here') : 'Nobody yet',
            'role' => $value === null || $value === '' ? 'Nobody yet' : 'Anyone with the ' . self::roleLabel($value) . ' role',
            'department_head' => 'The head of the department',
            'run_starter' => 'The person who starts the process',
            'previous_doer' => 'The person who did the step before',
            'subject_manager' => 'The manager of the person it is about',
            'dynamic_field' => 'A person named when it starts',
            default => 'Nobody yet',
        };
    }
}
