<?php

namespace App\Services\TaskManagement;

use App\Domain\MasterSetup\TenantClock;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * THE OVERDUE-TASK RULE, WRITTEN ONCE (S1, 30 Dec 2026; owner decision of 29 Dec: G2G owns it, the Shared Inference Engine is not asked).
 *
 * Before this class sixteen places of the back end and five of the front end each decided for themselves that a task is late. They agreed on a skeleton (`task_date` strictly before "today",
 * not finished) and disagreed on four things; on organisation 6 of the development database, on one day, they gave 555, 560, 666, 667 and 671 tasks
 * (Docs/week-2026-12-28/DECISION-overdue-rule-owner.md has the table). This is the one answer.
 *
 * THE RULE, IN PLAIN WORDS
 *  - A task has a DUE DATE (`task.task_date`, a date). The due date lasts to the END of that day in the ORGANISATION'S OWN time zone (`TenantClock`), so a task due today is not late today
 *    (that is how every old place already read it), and it becomes late at 00:00 of the next day where the organisation is, not at 05:30 as the UTC day made it for an Indian organisation.
 *  - `time_end` is a time slot (a calendar block), not a deadline. No old place compared it, and the SLA (`TaskSla`) only FILLS a due date and time when a task is made without one. Neither
 *    is part of this rule. (Both are "different questions": a slot ending, an SLA breached.)
 *  - FINISHED words: COMPLETED, COMPLETE, DONE, CLOSED, after trim and capitals (only COMPLETED is stored today; the others are what other places already treated as finished). A finished task is
 *    never late, even while its approval is still pending: the person has done their part.
 *  - PAUSED words: ON HOLD, ON-HOLD. A paused task is not late while it is paused: its clock is stopped.
 *  - Every other word, a blank and a missing status are OPEN (the rest of the code already reads a blank status as PENDING). The rule can only under-state: an unknown word never makes a task late.
 *  - A task with no due date is never late. A deleted task is never late (callers filter `deleted_at`; `ofRow` checks it too). An ongoing responsibility has no due date and is never late.
 *  - DAYS LATE = the whole days from the due date to the organisation's today (due yesterday = 1).
 *  - The academic year (`SYEAR`) is a SCOPE a screen may choose, not part of the verdict: this class does not look at it.
 *
 * ONE DEFINITION, TWO FORMS. `isOverdue` judges one task; `sql` is the same rule as a condition for counting many tasks in one query. The tests run both over the same boundary table
 * (tests/Fixtures/overdue_cases.json, which the front end's lib/task/overdue.ts also reads) and over the same rows, so they cannot drift apart.
 *
 * WHAT A TRIGGER MAY DO WITH IT. Nothing fires on a late task today (`task.overdue` is catalogued as deferred). When something does, `triggerKey` is the idempotency key (task + day + action) and
 * `isNewlyOverdue` keeps it from announcing a dead backlog on its first run: organisation 6 holds hundreds of tasks that became late months ago and none in the last 30 days.
 */
final class TaskOverdue
{
    /** The words that mean the work is done. */
    public const FINISHED = ['COMPLETED', 'COMPLETE', 'DONE', 'CLOSED'];

    /** The words that mean the work is paused. */
    public const PAUSED = ['ON HOLD', 'ON-HOLD'];

    /** The canonical form of a status (the same spellings `TaskStatusTransitionService::normalise` folds): capitals, no outer spaces, a blank is PENDING. */
    public static function canonical(?string $status): string
    {
        $status = strtoupper(trim((string) $status));

        return match ($status) {
            'IN PROGRESS', 'IN-PROGRES' => 'IN-PROGRESS',
            '' => 'PENDING',
            default => $status,
        };
    }

    public static function isFinished(?string $status): bool
    {
        return \in_array(self::canonical($status), self::FINISHED, true);
    }

    public static function isPaused(?string $status): bool
    {
        return \in_array(self::canonical($status), self::PAUSED, true);
    }

    /** Still to be done (not finished). A paused task is open. */
    public static function isOpen(?string $status): bool
    {
        return ! self::isFinished($status);
    }

    /** The due DAY (`Y-m-d`) of what a column or a model hands over (a date, a date-time, a Carbon), or null when there is none. */
    public static function dueDay(mixed $taskDate): ?string
    {
        if ($taskDate instanceof DateTimeInterface) {
            return $taskDate->format('Y-m-d');
        }
        if (! \is_string($taskDate) || preg_match('/^(\d{4}-\d{2}-\d{2})/', trim($taskDate), $m) !== 1) {
            return null;
        }

        return $m[1] === '0000-00-00' ? null : $m[1];
    }

    /** THE RULE for one task. `$today` is the ORGANISATION'S day (`TaskOverdue::today($tenantId)`), as `Y-m-d`. */
    public static function isOverdue(?string $status, mixed $taskDate, string $today): bool
    {
        self::assertDay($today);
        $due = self::dueDay($taskDate);

        return $due !== null && $due < $today && ! self::isFinished($status) && ! self::isPaused($status);
    }

    /** The same rule for a row or a model (`status`, `task_date`, `deleted_at`): a deleted task is never late. */
    public static function ofRow(object|array $task, string $today): bool
    {
        $get = static fn (string $key): mixed => \is_array($task) ? ($task[$key] ?? null) : ($task->{$key} ?? null);
        $deleted = $get('deleted_at');
        if ($deleted !== null && $deleted !== '') {
            return false;
        }

        return self::isOverdue($get('status') === null ? null : (string) $get('status'), $get('task_date'), $today);
    }

    /** Whole days late (due yesterday = 1); 0 for a task that is not late. */
    public static function daysOverdue(?string $status, mixed $taskDate, string $today): int
    {
        if (! self::isOverdue($status, $taskDate, $today)) {
            return 0;
        }
        $gap = (new DateTimeImmutable((string) self::dueDay($taskDate)))->diff(new DateTimeImmutable($today));

        return $gap->invert === 1 ? 0 : (int) $gap->days;
    }

    /** The first day on which the rule calls a task with this due date late (the day after it), or null without a due date. */
    public static function becameOverdueOn(mixed $taskDate): ?string
    {
        $due = self::dueDay($taskDate);

        return $due === null ? null : (new DateTimeImmutable($due))->modify('+1 day')->format('Y-m-d');
    }

    /** Late, and late for no more than `$withinDays` days: what a trigger announces, so that switching one on does not announce the whole old backlog. */
    public static function isNewlyOverdue(?string $status, mixed $taskDate, string $today, int $withinDays = 7): bool
    {
        $days = self::daysOverdue($status, $taskDate, $today);

        return $days >= 1 && $days <= max(1, $withinDays);
    }

    /** The idempotency key of one thing done about one late task on one day (task + day + action): a re-run, or a second clock, writes the same key and so the same single row. */
    public static function triggerKey(int $tenantId, int $taskId, string $day, string $action): string
    {
        self::assertDay($day);
        if ($tenantId <= 0 || $taskId <= 0 || preg_match('/^[a-z0-9_.-]{1,40}$/', $action) !== 1) {
            throw new InvalidArgumentException('A trigger key needs an organisation, a task and an action written in lower case letters, digits, dots, dashes or underscores.');
        }

        return 'task.overdue:' . $tenantId . ':' . $taskId . ':' . $day . ':' . $action;
    }

    /** The organisation's own today (`Y-m-d`): the day every place must hand to the rule, not the server's. */
    public static function today(int $tenantId): string
    {
        return TenantClock::today($tenantId);
    }

    /** The organisation's own day at a given INSTANT (for code that is handed a clock, like the Intelligence detectors, and must not read the real one). */
    public static function todayAt(int $tenantId, DateTimeInterface $instant): string
    {
        return CarbonImmutable::instance($instant)->setTimezone(TenantClock::timezone($tenantId))->toDateString();
    }

    /**
     * THE SAME RULE AS A CONDITION for counting or listing many tasks in one query. It holds ONE `?`: the organisation's today. A caller keeps its own scope (organisation, `deleted_at`, the
     * year, the person); this is only the verdict. `$alias` is the table alias of `task` in the query.
     */
    public static function sql(string $alias = 't'): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            throw new InvalidArgumentException('The table alias must be a plain name.');
        }
        $words = static fn (array $list): string => implode(',', array_map(static fn (string $w): string => "'" . $w . "'", $list));

        // `> '1000-01-01'` keeps a zero date ('0000-00-00', which a non-strict host can hold) and an empty string out, exactly as `dueDay` treats them
        return "({$alias}.task_date IS NOT NULL AND {$alias}.task_date > '1000-01-01' AND {$alias}.task_date < ? AND UPPER(TRIM(COALESCE({$alias}.status, ''))) NOT IN (" . $words(array_merge(self::FINISHED, self::PAUSED)) . '))';
    }

    /** The same condition with the day written into it (for code that builds one SQL string and has no bindings): the day is checked, so nothing but a date can get in. */
    public static function sqlOn(string $alias, string $day): string
    {
        self::assertDay($day);

        return str_replace('?', "'" . $day . "'", self::sql($alias));
    }

    private static function assertDay(string $day): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            throw new InvalidArgumentException('"' . $day . '" is not a day written as year-month-day.');
        }
    }
}
