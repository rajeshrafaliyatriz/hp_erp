<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Agent\OrgDataReader;

/** The shared read-only look at an organisation's own data, with what G2G means by its tables. */
class G2gDataReader extends OrgDataReader
{
    /** What the application itself means by words people use, so they are not guessed. */
    private const MEANING = [
        'task' => 'The due date is task_date (there is no due_date column). Overdue: task_date < today and status != COMPLETED. '
            . 'Waiting for approval: status = COMPLETED and approve_status != approved (there is no "Pending Review" status). '
            . 'The owner is task_allocated_to. What the employee wrote on finishing is in completion_remark, taskcompletation_remarks and reply. days_overdue in the returned rows is already counted: use it, never work it out.',
    ];

    /** Told to the agent before its first read, so these are never guessed. */
    public static function meanings(): string
    {
        return implode(' ', array_map(static fn ($t, $m) => "Table {$t}: {$m}", array_keys(self::MEANING), self::MEANING));
    }

    protected function tableMeanings(): array
    {
        return self::MEANING;
    }
}
